import hmac
import hashlib
import json
import logging
import time
from uuid import uuid4
from io import BytesIO
from zipfile import ZipFile
from xml.etree import ElementTree
import os
from agent_graph import build_graph
from contextlib import AsyncExitStack, asynccontextmanager
from typing import Annotated

import httpx
from fastapi import Depends, FastAPI, File, Form, Header, HTTPException, Request, UploadFile
from pydantic import BaseModel, Field
from langgraph.checkpoint.postgres.aio import AsyncPostgresSaver
from redis.asyncio import Redis
from redis.exceptions import RedisError
from psycopg import Error as PostgresError
from psycopg.rows import dict_row
from psycopg_pool import AsyncConnectionPool
from pypdf import PdfReader


MAX_AUDIO_BYTES = 16_000_000
AUDIO_TYPES = {"audio/ogg", "application/ogg", "audio/mpeg", "audio/mp4", "audio/wav", "audio/x-wav"}


@asynccontextmanager
async def lifespan(app: FastAPI):
    async with AsyncExitStack() as stack:
        client = await stack.enter_async_context(httpx.AsyncClient(
            base_url=os.environ.get("AGENT_PROVIDER_URL", "https://api.groq.com/openai/v1/").rstrip("/") + "/",
            timeout=httpx.Timeout(20, connect=2),
        ))
        app.state.inference_client = client
        app.state.checkpointer = None
        app.state.memory = None
        if os.environ.get("AGENT_REDIS_URL"):
            app.state.memory = await stack.enter_async_context(Redis.from_url(
                os.environ["AGENT_REDIS_URL"], socket_timeout=2, socket_connect_timeout=2))
        if os.environ.get("AGENT_CHECKPOINT_DSN"):
            pool = await stack.enter_async_context(AsyncConnectionPool(
                os.environ["AGENT_CHECKPOINT_DSN"], min_size=0, max_size=3, timeout=8, open=False,
                kwargs={"autocommit": True, "prepare_threshold": 0, "row_factory": dict_row}))
            saver = AsyncPostgresSaver(pool)
            await saver.setup()
            app.state.checkpointer = saver
        yield


app = FastAPI(title="Servicio de IA de EPSA El Portillo", lifespan=lifespan, docs_url=None, redoc_url=None, openapi_url=None)


class CompletionRequest(BaseModel):
    model: str
    messages: list[dict] = Field(min_length=2, max_length=2)
    max_completion_tokens: int = Field(default=800, ge=1, le=800)
    temperature: float = Field(default=0, ge=0, le=1)
    response_format: dict[str, str]
    reasoning_effort: str | None = None
    thread_id: str | None = Field(default=None, pattern=r"^[a-f0-9]{64}$")


def provider_headers(authorization: Annotated[str | None, Header()] = None) -> dict[str, str]:
    token = os.environ.get("AGENT_AI_TOKEN", "")
    provided = (authorization or "").encode()
    if not token or not hmac.compare_digest(provided, f"Bearer {token}".encode()):
        raise HTTPException(401, "Acceso al servicio de IA no autorizado.")
    key = os.environ.get("GROQ_API_KEY")
    if not key:
        raise HTTPException(503, "El proveedor de IA no está configurado.")
    return {"Authorization": f"Bearer {key}"}


async def infer(request: Request, path: str, headers: dict[str, str], timeout: int, **kwargs):
    try:
        response = await request.app.state.inference_client.post(
            path, headers=headers, timeout=httpx.Timeout(timeout, connect=2), **kwargs
        )
        response.raise_for_status()
        return response.json()
    except httpx.TimeoutException as error:
        raise HTTPException(504, "El proveedor de IA superó el tiempo de espera.") from error
    except (httpx.HTTPError, ValueError) as error:
        raise HTTPException(502, "El proveedor de IA no devolvió un resultado válido.") from error


@app.get("/health")
async def health():
    return {"status": "ready"}


def operational_memory(analysis: dict) -> dict:
    actions = ("search_knowledge", "create_ticket", "escalate_to_human", "clarify", "greet")
    return {
        "action": analysis.get("action") if analysis.get("action") in actions else None,
        "intentions": [item for item in analysis.get("intentions", []) if isinstance(item, str) and item in actions][:5]
        if isinstance(analysis.get("intentions"), list) else [],
        "question": analysis.get("question") if analysis.get("question") in ("location", "account_owner", "details", "previous_case") else None,
        "category": analysis.get("category") if analysis.get("category") in ("fuga", "falta_agua", "medidor", "servicio", "otro") else None,
    }


async def recover_memory(memory, graph, config, key):
    if memory:
        try:
            cached = await memory.get(key)
            if cached:
                return operational_memory(json.loads(cached))
        except (RedisError, ValueError, TypeError):
            logging.warning("Temporary agent memory unavailable")
    if config:
        try:
            previous = await graph.aget_state(config)
            return operational_memory(previous.values.get("analysis", {})) if previous.values else {}
        except PostgresError:
            logging.warning("Checkpoint recovery unavailable")
    return {}


@app.post("/chat/completions")
async def complete(request: Request, payload: CompletionRequest, headers: Annotated[dict, Depends(provider_headers)]):
    models = {
        os.environ.get("GROQ_AGENT_MODEL", "openai/gpt-oss-20b"),
        os.environ.get("GROQ_VISION_MODEL", "qwen/qwen3.8-27b"),
    }
    if payload.model not in models:
        raise HTTPException(422, "El modelo no está configurado para este agente.")
    async def classify(body):
        return await infer(request, "chat/completions", headers, 12, json=body)

    try:
        # Persist text turns only; images must never be stored by the graph.
        saver = request.app.state.checkpointer if payload.thread_id and isinstance(payload.messages[1].get("content"), str) else None
        config = {"configurable": {"thread_id": payload.thread_id}} if saver else None
        graph = build_graph(classify, saver)
        body = payload.model_dump(exclude_none=True, exclude={"thread_id"})
        memory = request.app.state.memory
        key = "epsa:agent:" + payload.thread_id if payload.thread_id else None
        if key and isinstance(body["messages"][1].get("content"), str):
            prior = await recover_memory(memory, graph, config, key)
            try:
                content = json.loads(body["messages"][1]["content"])
                if isinstance(content, dict) and prior.get("action"):
                    content["memoria_operativa_previa"] = prior
                    body["messages"][1]["content"] = json.dumps(content, ensure_ascii=False)
            except ValueError:
                pass
        state = await graph.ainvoke({"payload": body}, config=config)
        if key and isinstance(payload.messages[1].get("content"), str) and memory:
            try:
                await memory.set(key, json.dumps(operational_memory(state["analysis"])),
                                 ex=max(60, min(86400, int(os.getenv("AGENT_MEMORY_TTL", "900")))))
            except RedisError:
                logging.warning("Temporary agent memory write unavailable")
        return state["result"]
    except ValueError as error:
        raise HTTPException(502, "Respuesta de IA no válida.") from error


@app.post("/diagnostics")
async def diagnostics(request: Request, headers: Annotated[dict, Depends(provider_headers)]):
    started = time.monotonic()
    saver, memory = request.app.state.checkpointer, request.app.state.memory
    thread_id = hashlib.sha256(("diagnostic:" + uuid4().hex).encode()).hexdigest()
    config = {"configurable": {"thread_id": thread_id}}
    key = "epsa:agent:" + thread_id
    result = {"groq": False, "redis": False, "checkpoints": False, "isolated": False}
    try:
        if not saver or not memory:
            return result
        payload = CompletionRequest(model=os.getenv("GROQ_AGENT_MODEL", "openai/gpt-oss-20b"),
            messages=[{"role": "system", "content": "Devuelve exclusivamente JSON con action=clarify y question=location."},
                      {"role": "user", "content": '{"mensaje":"Prueba sintética de memoria"}'}],
            response_format={"type": "json_object"}, thread_id=thread_id)
        response = await complete(request, payload, headers)
        result["groq"] = json.loads(response["choices"][0]["message"]["content"]).get("action") == "clarify"
        graph = build_graph(None, saver)
        cached = await recover_memory(memory, graph, None, key)
        result["redis"] = cached.get("question") == "location" and await memory.ttl(key) > 0
        await memory.delete(key)
        recovered = await recover_memory(memory, graph, config, key)
        result["checkpoints"] = recovered.get("question") == "location"
        other = {"configurable": {"thread_id": hashlib.sha256(uuid4().bytes).hexdigest()}}
        result["isolated"] = not (await graph.aget_state(other)).values
    except (HTTPException, PostgresError, RedisError, ValueError):
        logging.warning("Agent diagnostic incomplete")
    finally:
        if memory:
            try:
                await memory.delete(key)
            except RedisError:
                pass
        if saver:
            try:
                await saver.adelete_thread(thread_id)
            except PostgresError:
                pass
    return {**result, "elapsed_ms": round((time.monotonic() - started) * 1000)}


@app.post("/documents/extract")
async def extract_document(file: Annotated[UploadFile, File()], authorization: Annotated[str | None, Header()] = None):
    expected = os.environ.get("AGENT_AI_TOKEN", "")
    if not expected or not hmac.compare_digest(authorization or "", "Bearer " + expected):
        raise HTTPException(401, "Acceso no autorizado.")
    body = await file.read(5_000_001)
    if len(body) > 5_000_000:
        raise HTTPException(413, "Documento demasiado grande.")
    try:
        name = (file.filename or "").lower()
        if name.endswith(".pdf") and body.startswith(b"%PDF"):
            reader = PdfReader(BytesIO(body))
            if len(reader.pages) > 100 or reader.is_encrypted:
                raise ValueError("PDF no admitido")
            text = "\n".join(page.extract_text() or "" for page in reader.pages)
        elif name.endswith(".docx"):
            with ZipFile(BytesIO(body)) as archive:
                info = archive.getinfo("word/document.xml")
                if info.file_size > 10_000_000:
                    raise ValueError("Documento demasiado grande")
                root = ElementTree.fromstring(archive.read(info))
            namespace = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"
            text = "\n".join("".join(node.text or "" for node in paragraph.iter(namespace + "t")) for paragraph in root.iter(namespace + "p"))
        elif name.endswith(".txt"):
            text = body.decode("utf-8")
        else:
            raise ValueError("Formato no admitido")
        text = text.strip()
        if not text or len(text) > 200_000:
            raise ValueError("Texto vacío o demasiado extenso")
        return {"text": text}
    except Exception as error:
        raise HTTPException(422, "No se pudo extraer texto válido del documento.") from error


@app.post("/audio/transcriptions")
async def transcribe(
    request: Request,
    headers: Annotated[dict, Depends(provider_headers)],
    file: Annotated[UploadFile, File()],
    model: Annotated[str, Form()],
):
    if model != os.environ.get("GROQ_AUDIO_MODEL", "whisper-large-v3-turbo"):
        raise HTTPException(422, "El modelo de audio no está configurado.")
    if file.content_type not in AUDIO_TYPES:
        raise HTTPException(415, "Formato de audio no admitido.")
    body = await file.read(MAX_AUDIO_BYTES + 1)
    if not body or len(body) > MAX_AUDIO_BYTES:
        raise HTTPException(413, "El audio debe ser menor o igual a 16 MB.")

    return await infer(
        request, "audio/transcriptions", headers, 22,
        files={"file": (file.filename, body, file.content_type)},
        data={"model": model, "language": "es", "response_format": "json"},
    )
