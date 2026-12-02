import base64
import hashlib
import json
import re
import secrets
from urllib.parse import parse_qs, urlparse

import httpx
import pytest

from atropim_mcp.config import load_config
from atropim_mcp.oauth import Sealer, load_clients
from atropim_mcp.server import create_app

pytestmark = pytest.mark.anyio

BASE = "https://mcp.example"
REDIRECT = "https://hub.example/oauth/connectors/pim/callback"
SECRET = "s" * 40
ATRO_TOKEN = base64.b64encode(b"alice:raw-token").decode()


@pytest.fixture
async def setup(tmp_path, atropim):
    clients = tmp_path / "clients.json"
    clients.write_text(json.dumps([
        {"client_id": "hub", "client_name": "Hub", "client_secret": "env:HUB_SECRET", "redirect_uris": [REDIRECT]},
        {"client_id": "reader", "client_secret": SECRET, "redirect_uris": [REDIRECT], "groups": ["catalog-read"]},
    ]))
    alive = {"ok": True}

    def session(req: httpx.Request) -> httpx.Response:
        if req.headers["Authorization"] == "Basic " + base64.b64encode(b"alice:pw").decode():
            return httpx.Response(200, json={"authorizationToken": ATRO_TOKEN})
        return httpx.Response(401)

    fake = atropim({
        "GET /api/userSession": session,
        "GET /api/": lambda r: httpx.Response(200 if alive["ok"] else 401, json={}),
        "POST /api/destroyAuthToken": {},
        "GET /api/Product": lambda r: httpx.Response(200, json={"total": 0, "list": []})
        if r.headers.get("Authorization-Token") == ATRO_TOKEN else httpx.Response(401),
    })
    env = {"ATROPIM_URL": "http://pim.test", "MCP_TRANSPORT": "http", "MCP_BASE_URL": BASE,
           "MCP_CLIENTS_FILE": str(clients), "MCP_TOKEN_KEY": "k" * 40, "ATROPIM_TOOL_GROUPS": "all",
           "HUB_SECRET": SECRET}
    import os
    os.environ["HUB_SECRET"] = SECRET
    app = create_app(load_config(env, []), fake.client())
    async with app.router.lifespan_context(app):
        yield app, fake, alive


async def connect(app, client_id="hub", password="pw"):
    """Run the browser part of the flow; returns the token response and the http client."""
    http = httpx.AsyncClient(transport=httpx.ASGITransport(app=app), base_url=BASE)
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
    r = await http.get("/authorize", params={
        "response_type": "code", "client_id": client_id, "redirect_uri": REDIRECT, "state": "xyz",
        "code_challenge": challenge, "code_challenge_method": "S256", "resource": f"{BASE}/mcp",
    })
    assert r.status_code == 302, r.text
    login = urlparse(r.headers["location"])
    page = await http.get(f"{login.path}?{login.query}")
    assert "Sign in to AtroPIM" in page.text
    sealed = re.search(r'name="request" value="([^"]+)"', page.text).group(1)
    r = await http.post("/login", data={"request": sealed, "username": "alice", "password": password, "allow": ""})
    return http, r, verifier


async def tokens(app, client_id="hub"):
    http, r, verifier = await connect(app, client_id)
    q = parse_qs(urlparse(r.headers["location"]).query)
    assert q["state"] == ["xyz"] and q["iss"] == [BASE]
    r = await http.post("/token", auth=(client_id, SECRET), data={
        "client_id": client_id, "grant_type": "authorization_code", "code": q["code"][0], "redirect_uri": REDIRECT,
        "code_verifier": verifier, "resource": f"{BASE}/mcp",
    })
    assert r.status_code == 200, r.text
    return http, r.json(), q["code"][0], verifier


async def mcp(http, token, method, params=None):
    r = await http.post("/mcp", headers={"Authorization": f"Bearer {token}", "Accept": "application/json, text/event-stream",
                                         "MCP-Protocol-Version": "2025-06-18"},
                        json={"jsonrpc": "2.0", "id": 1, "method": method, "params": params or {}})
    return r


async def test_metadata_advertises_the_server(setup):
    app, _, _ = setup
    async with httpx.AsyncClient(transport=httpx.ASGITransport(app=app), base_url=BASE) as http:
        prm = (await http.get("/.well-known/oauth-protected-resource/mcp")).json()
        asm = (await http.get("/.well-known/oauth-authorization-server")).json()
        unauth = await http.post("/mcp", json={})
    assert prm["resource"] == f"{BASE}/mcp"
    assert asm["issuer"].rstrip("/") == BASE
    assert "registration_endpoint" not in asm
    assert unauth.status_code == 401 and "resource_metadata" in unauth.headers["www-authenticate"]


async def test_full_flow_calls_atropim_as_the_signed_in_user(setup):
    app, fake, _ = setup
    http, tok, code, verifier = await tokens(app)
    assert tok["expires_in"] == 3600 and tok["refresh_token"]
    assert ATRO_TOKEN not in json.dumps(tok)
    r = await mcp(http, tok["access_token"], "tools/call", {"name": "search_records", "arguments": {"entity": "Product"}})
    assert r.status_code == 200, r.text
    assert r.json()["result"]["isError"] is False
    assert fake.requests[-1].headers["Authorization-Token"] == ATRO_TOKEN

    # Codes are single use.
    r = await http.post("/token", auth=("hub", SECRET), data={
        "client_id": "hub", "grant_type": "authorization_code", "code": code, "redirect_uri": REDIRECT, "code_verifier": verifier})
    assert r.status_code == 400 and r.json()["error"] == "invalid_grant"


async def test_wrong_password_shows_the_form_again_and_throttles(setup):
    app, fake, _ = setup
    for _ in range(5):
        _, r, _ = await connect(app, password="bad")
        assert r.status_code == 401 and "Wrong username or password" in r.text
    _, r, _ = await connect(app, password="pw")
    assert "Too many failed sign-ins" in r.text
    assert sum(q.url.path == "/api/userSession" for q in fake.requests) == 5


async def test_refresh_fails_once_the_atropim_session_has_ended(setup):
    app, _, alive = setup
    http, tok, _, _ = await tokens(app)
    refresh = {"client_id": "hub", "grant_type": "refresh_token", "refresh_token": tok["refresh_token"]}
    r = await http.post("/token", auth=("hub", SECRET), data=refresh)
    assert r.status_code == 200, r.text
    alive["ok"] = False
    r = await http.post("/token", auth=("hub", SECRET), data=refresh)
    assert r.status_code == 400 and r.json()["error"] == "invalid_grant"


async def test_tokens_are_bound_to_their_client(setup):
    app, _, _ = setup
    http, tok, _, _ = await tokens(app)
    r = await http.post("/token", auth=("reader", SECRET),
                        data={"client_id": "reader", "grant_type": "refresh_token", "refresh_token": tok["refresh_token"]})
    assert r.status_code == 400


async def test_revoke_ends_the_atropim_session(setup):
    app, fake, _ = setup
    http, tok, _, _ = await tokens(app)
    r = await http.post("/revoke", auth=("hub", SECRET), data={"client_id": "hub", "token": tok["refresh_token"]})
    assert r.status_code == 200, r.text
    assert fake.requests[-1].url.path == "/api/destroyAuthToken"
    assert fake.body() == {"token": "raw-token"}


async def test_access_token_is_refused_once_the_atropim_session_has_ended(setup):
    app, _, alive = setup
    http, tok, _, _ = await tokens(app)
    assert (await mcp(http, tok["access_token"], "tools/list")).status_code == 200
    alive["ok"] = False
    await http.post("/revoke", auth=("hub", SECRET), data={"client_id": "hub", "token": tok["access_token"]})
    r = await mcp(http, tok["access_token"], "tools/list")
    assert r.status_code == 401 and "invalid_token" in r.headers["www-authenticate"]


async def test_client_groups_narrow_the_tools(setup):
    app, _, _ = setup
    http, tok, _, _ = await tokens(app, "reader")
    names = {t["name"] for t in (await mcp(http, tok["access_token"], "tools/list")).json()["result"]["tools"]}
    assert "search_records" in names and "update_record" not in names
    r = await mcp(http, tok["access_token"], "tools/call",
                  {"name": "delete_record", "arguments": {"entity": "Product", "id": "p1"}})
    assert r.json()["result"]["isError"] is True


def test_sealed_tokens_cannot_change_kind():
    s = Sealer("k" * 40)
    t = s.seal("refresh", {"a": 1}, 60)
    assert s.open("refresh", t)["a"] == 1
    assert s.open("access", t) is None
    assert Sealer("x" * 40).open("refresh", t) is None


def test_clients_file_rejects_short_secrets(tmp_path):
    f = tmp_path / "c.json"
    f.write_text(json.dumps([{"client_id": "a", "client_secret": "short", "redirect_uris": [REDIRECT]}]))
    with pytest.raises(ValueError, match="at least 32"):
        load_clients(f, {})
