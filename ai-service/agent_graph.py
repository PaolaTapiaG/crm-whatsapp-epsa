import json
from typing import TypedDict

from langgraph.graph import END, START, StateGraph


class AgentState(TypedDict, total=False):
    payload: dict
    result: dict
    analysis: dict


def build_graph(infer, checkpointer=None):
    """Inference graph. Laravel remains responsible for authorized CRM actions."""
    async def classify(state: AgentState):
        return {"result": await infer(state["payload"])}

    def validate(state: AgentState):
        result = state["result"]
        choices = result.get("choices")
        if not isinstance(choices, list) or not choices:
            raise ValueError("missing provider choices")
        content = choices[0].get("message", {}).get("content")
        if not isinstance(content, str):
            raise ValueError("invalid provider response")
        analysis = json.loads(content)
        if not isinstance(analysis, dict):
            raise ValueError("provider response must be a JSON object")
        return {"analysis": analysis}

    graph = StateGraph(AgentState)
    graph.add_node("classify", classify)
    graph.add_node("validate", validate)
    graph.add_edge(START, "classify")
    graph.add_edge("classify", "validate")
    graph.add_edge("validate", END)
    return graph.compile(checkpointer=checkpointer)
