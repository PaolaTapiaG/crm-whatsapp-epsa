import json

import httpx
import pytest
from fastapi.testclient import TestClient

from main import app


@pytest.fixture
def inference(monkeypatch):
    requests = []
    monkeypatch.setenv("AGENT_AI_TOKEN", "internal-test")
    monkeypatch.setenv("GROQ_API_KEY", "provider-test")

    async def handler(request: httpx.Request):
        requests.append(request)
        if request.url.path.endswith("chat/completions"):
            return httpx.Response(200, json={"choices": [{"message": {"content": "{}"}}]})
        return httpx.Response(200, json={"text": "Consulta de prueba"})

    original_post = httpx.AsyncClient.post

    async def mocked_post(client, *args, **kwargs):
        async with httpx.AsyncClient(base_url=client.base_url, transport=httpx.MockTransport(handler)) as mock:
            return await original_post(mock, *args, **kwargs)

    monkeypatch.setattr(httpx.AsyncClient, "post", mocked_post)
    with TestClient(app) as client:
        yield client, requests


def test_completion_uses_service_auth_and_permitted_models(inference):
    client, requests = inference
    payload = {
        "model": "openai/gpt-oss-20b",
        "messages": [{"role": "system", "content": "Clasifica la consulta."}, {"role": "user", "content": "Horarios"}],
        "response_format": {"type": "json_object"},
    }
    url = "/chat/completions"
    headers = {"Authorization": "Bearer internal-test"}
    assert client.post(url, json=payload).status_code == 401
    assert client.post(url, json={**payload, "model": "otro"}, headers=headers).status_code == 422
    assert client.post(url, json=payload, headers=headers).json()["choices"][0]["message"]["content"] == "{}"
    assert len(requests) == 1
    assert requests[0].headers["Authorization"] == "Bearer provider-test"
    assert json.loads(requests[0].content)["messages"] == payload["messages"]


def test_transcription_forwards_ogg_and_rejects_other_formats(inference):
    client, requests = inference
    url = "/audio/transcriptions"
    headers = {"Authorization": "Bearer internal-test"}
    fields = {"model": "whisper-large-v3-turbo"}
    assert client.post(url, headers=headers, data=fields, files={"file": ("test.exe", b"data", "application/octet-stream")}).status_code == 415
    response = client.post(url, headers=headers, data=fields, files={"file": ("nota.ogg", b"test", "audio/ogg")})
    assert response.json() == {"text": "Consulta de prueba"}
    assert len(requests) == 1
    assert b'name="language"' in requests[0].content


def test_document_extraction_requires_auth_and_valid_content(inference):
    client, _ = inference
    url = "/documents/extract"
    files = {"file": ("reglamento.txt", b"Horario de prueba", "text/plain")}
    assert client.post(url, files=files).status_code == 401
    assert client.post(url, files=files, headers={"Authorization": "Bearer internal-test"}).json()["text"] == "Horario de prueba"
    assert client.post(url, files={"file": ("bad.pdf", b"invalid", "application/pdf")}, headers={"Authorization": "Bearer internal-test"}).status_code == 422
