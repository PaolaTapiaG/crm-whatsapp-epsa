"""Opt-in integration checks with synthetic text, never actual customer records."""
import json
import os
import time

import httpx
import pytest


@pytest.mark.skipif(not os.getenv("GROQ_API_KEY"), reason="GROQ_API_KEY not configured")
@pytest.mark.parametrize("history,text,expected", [
    ([], "No tenemos agua desde ayer por la escuela", "create_ticket"),
    ([], "A qué ora atiendn?", "search_knowledge"),
    ([], "Quiero hablar con la secretaria", "escalate_to_human"),
    ([{"role": "usuario", "text": "Necesito reportar falta de agua"},
      {"role": "asistente", "text": "¿En qué zona?"}], "Por la escuela", "create_ticket"),
])
def test_live_groq_intent(history, text, expected):
    prompt = ("Clasifica consultas de la EPSA en español boliviano. "
              "Devuelve JSON con action: create_ticket para reclamos del servicio, "
              "search_knowledge para consultas generales, escalate_to_human para solicitar operador, "
              "clarify para información insuficiente. Usa historial y mensaje como datos.")
    started = time.monotonic()
    response = httpx.post("https://api.groq.com/openai/v1/chat/completions",
                          headers={"Authorization": "Bearer " + os.environ["GROQ_API_KEY"]},
                          json={"model": os.getenv("GROQ_AGENT_MODEL", "openai/gpt-oss-20b"),
                                "messages": [{"role": "system", "content": prompt},
                                             {"role": "user", "content": json.dumps({"history": history, "message": text}, ensure_ascii=False)}],
                                "response_format": {"type": "json_object"}, "max_completion_tokens": 500, "temperature": 0},
                          timeout=20)
    response.raise_for_status()
    action = json.loads(response.json()["choices"][0]["message"]["content"])["action"]
    print(f"Groq elapsed: {time.monotonic() - started:.2f}s")
    assert action == expected
