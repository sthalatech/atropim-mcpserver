import json
from collections.abc import Callable
from typing import Any

import httpx
import pytest

METADATA = {
    "scopes": {
        "Product": {"entity": True, "object": True, "acl": True, "hasAttribute": True},
        "Category": {"entity": True, "object": True, "acl": True},
        "AuthToken": {"entity": True, "acl": False},
        "Connection": {"entity": True, "object": True, "acl": True},
        "User": {"entity": True, "object": True, "acl": True},
    },
    "entityDefs": {
        "Product": {
            "fields": {
                "id": {"type": "varchar"},
                "name": {"type": "varchar", "required": True},
                "sku": {"type": "varchar"},
                "status": {"type": "enum", "options": ["draft", "ready"]},
                "data": {"type": "jsonObject"},
                "mainImage": {"type": "file"},
                "categories": {"type": "linkMultiple", "notStorable": True},
            },
            "links": {"categories": {"type": "manyMany", "entity": "Category"}},
            "collection": {"textFilterFields": ["name", "sku", "type"]},
        },
        "Category": {"fields": {"id": {"type": "varchar"}, "name": {"type": "varchar"}}},
        "AuthToken": {"fields": {"id": {"type": "varchar"}, "token": {"type": "varchar"}}},
        "Connection": {"fields": {"id": {"type": "varchar"}, "oauthToken": {"type": "varchar"}}},
        "User": {"fields": {"id": {"type": "varchar"}, "userName": {"type": "varchar"}}},
    },
}


class FakeAtroPIM:
    """Routes 'METHOD /api/path' to JSON bodies or callables, and records every request."""

    def __init__(self, routes: dict[str, Any] | None = None):
        self.routes: dict[str, Any] = {"GET /api/metadata": METADATA, **(routes or {})}
        self.requests: list[httpx.Request] = []

    def handler(self, request: httpx.Request) -> httpx.Response:
        self.requests.append(request)
        route = self.routes.get(f"{request.method} {request.url.path}")
        if callable(route):
            return route(request)
        if route is None:
            return httpx.Response(404)
        return httpx.Response(200, json=route)

    def client(self) -> httpx.AsyncClient:
        return httpx.AsyncClient(transport=httpx.MockTransport(self.handler))

    def body(self, i: int = -1) -> Any:
        return json.loads(self.requests[i].content)


@pytest.fixture
def anyio_backend():
    return "asyncio"


@pytest.fixture
def atropim() -> Callable[..., FakeAtroPIM]:
    return FakeAtroPIM


@pytest.fixture(autouse=True)
def _no_metadata_cache():
    from atropim_mcp import atropim

    atropim._metadata_cache.clear()
