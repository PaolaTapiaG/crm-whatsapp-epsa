import hmac
import os
from contextlib import asynccontextmanager
from typing import Annotated

import httpx
from fastapi import Depends, FastAPI, File, Form, Header, HTTPException, Request, UploadFile
from pydantic import BaseModel, Field


MAX_AUDIO_BYTES = 16_000_000
AUDIO_TYPES = {"audio/ogg", "application/ogg", "audio/mpeg", "audio/mp4", "audio/wav", "audio/x-wav"}


@asynccontextmanager
async def lifespan(app: FastAPI):
    async with httpx.AsyncClient(
        base_url="https://api.groq.com/openai/v1/",
        timeout=httpx.Timeout(20, connect=2),
    ) as client:
        app.state.inference_client = client
        yield


app = FastAPI(title="Servicio de IA de EPSA El Portillo", lifespan=lifespan, docs_url=None, redoc_url=None, openapi_url=None)


class CompletionRequest(BaseModel):
    model: str
    messages: list[dict] = Field(min_length=2, max_length=2)
    max_completion_tokens: int = Field(default=800, ge=1, le=800)
    temperature: int = 0
    response_format: dict[str, str]
    reasoning_effort: str | None = None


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


@app.post("/chat/completions")
async def complete(request: Request, payload: CompletionRequest, headers: Annotated[dict, Depends(provider_headers)]):
    models = {
        os.environ.get("GROQ_AGENT_MODEL", "openai/gpt-oss-20b"),
        os.environ.get("GROQ_VISION_MODEL", "qwen/qwen3.8-27b"),
    }
    if payload.model not in models:
        raise HTTPException(422, "El modelo no está configurado para este agente.")
    return await infer(request, "chat/completions", headers, 12, json=payload.model_dump(exclude_none=True))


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
