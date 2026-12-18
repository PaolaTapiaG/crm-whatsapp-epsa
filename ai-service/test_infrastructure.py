import asyncio
import os
import sys
import json
import pytest

from agent_graph import build_graph
from langgraph.checkpoint.postgres.aio import AsyncPostgresSaver
from redis.asyncio import Redis


@pytest.fixture(scope="module")
def event_loop_policy():
    if sys.platform == "win32":
        return asyncio.WindowsSelectorEventLoopPolicy()
    return asyncio.DefaultEventLoopPolicy()


@pytest.mark.asyncio
async def test_real_checkpoint_and_redis():
    dsn = os.getenv("EPSA_TEST_POSTGRES")
    redis_url = os.getenv("EPSA_TEST_REDIS")
    if not dsn or not redis_url:
        pytest.skip("Requires isolated PostgreSQL and Redis test services")
    async def infer(payload):
        return {"choices": [{"message": {"content": json.dumps(payload)}}]}
    config = {"configurable": {"thread_id": "epsa-integration-test"}}
    async with AsyncPostgresSaver.from_conn_string(dsn) as saver:
        await saver.setup()
        graph = build_graph(infer, saver)
        await graph.ainvoke({"payload": {"message": "prueba"}}, config=config)
    async with AsyncPostgresSaver.from_conn_string(dsn) as saver:
        graph = build_graph(infer, saver)
        state = await graph.aget_state(config)
        assert state.values["payload"] == {"message": "prueba"}
        other = await graph.aget_state({"configurable": {"thread_id": "epsa-other-test"}})
        assert not other.values
    async with Redis.from_url(redis_url) as client:
        await client.set("epsa:integration:test", "ok", ex=60)
        assert await client.get("epsa:integration:test") == b"ok"
        assert await client.ttl("epsa:integration:test") > 0
