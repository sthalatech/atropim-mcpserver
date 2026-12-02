"""OAuth 2.1 authorization server in front of AtroPIM, which has no OAuth of its own.

A person signs in with their AtroPIM username and password on our page. We exchange those for an
AtroPIM auth token once and never store the password. Every token we issue is that AtroPIM token
sealed with AES-256-GCM, so the server keeps no token database and the AtroPIM token stays the
single source of truth: deactivate the user or end the session in AtroPIM and access ends at once.
"""

from __future__ import annotations

import base64
import hashlib
import html
import json
import logging
import os
import secrets
import time
import uuid
from collections import defaultdict, deque
from pathlib import Path
from typing import Any

import httpx
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from mcp.server.auth.middleware.client_auth import AuthenticationError, ClientAuthenticator
from mcp.server.auth.provider import (
    AccessToken,
    AuthorizationCode,
    AuthorizationParams,
    AuthorizeError,
    RefreshToken,
    TokenError,
    construct_redirect_uri,
)
from mcp.shared.auth import OAuthClientInformationFull, OAuthToken
from starlette.requests import Request
from starlette.responses import HTMLResponse, JSONResponse, PlainTextResponse, RedirectResponse, Response

from .atropim import basic_auth
from .groups import parse_groups

log = logging.getLogger("atropim_mcp.audit")

ACCESS_TTL = 60 * 60
REFRESH_TTL = 30 * 24 * 60 * 60
CODE_TTL = 60
LOGIN_TTL = 10 * 60
ALIVE_TTL = 60


class Client(OAuthClientInformationFull):
    groups: frozenset[str] | None = None


def load_clients(file: str | Path, env: dict[str, str] | None = None) -> dict[str, Client]:
    """Pre-registered clients from a JSON file. Secrets may be ``env:NAME`` references."""
    env = dict(os.environ) if env is None else env
    clients: dict[str, Client] = {}
    for c in json.loads(Path(file).read_text()):
        client_id = str(c.get("client_id") or "")
        uris = c.get("redirect_uris")
        if not client_id or not isinstance(uris, list) or not uris:
            raise ValueError(f"{file}: each client needs client_id and redirect_uris")
        secret = c.get("client_secret")
        if isinstance(secret, str) and secret.startswith("env:"):
            secret = env.get(secret[4:])
            if not secret:
                raise ValueError(f"{file}: {c['client_secret']} is not set")
        if secret is not None and len(secret) < 32:
            raise ValueError(f"{file}: client {client_id} secret must be at least 32 characters")
        clients[client_id] = Client(
            client_id=client_id,
            client_secret=secret,
            client_name=c.get("client_name") or client_id,
            redirect_uris=uris,
            token_endpoint_auth_method=c.get("token_endpoint_auth_method")
            or ("client_secret_basic" if secret else "none"),
            grant_types=["authorization_code", "refresh_token"],
            response_types=["code"],
            groups=parse_groups(c["groups"]) if c.get("groups") else None,
        )
    return clients


class Sealer:
    """Authenticated encryption for the tokens we hand out. ``kind`` is bound in, so tokens cannot be swapped."""

    def __init__(self, secret: str):
        if len(secret) < 32:
            raise ValueError("MCP_TOKEN_KEY must be at least 32 characters")
        self._aead = AESGCM(hashlib.sha256(secret.encode()).digest())

    def seal(self, kind: str, payload: dict[str, Any], ttl: int) -> str:
        nonce = os.urandom(12)
        body = json.dumps({**payload, "exp": int(time.time()) + ttl}, separators=(",", ":")).encode()
        return base64.urlsafe_b64encode(nonce + self._aead.encrypt(nonce, body, kind.encode())).decode().rstrip("=")

    def open(self, kind: str, token: str) -> dict[str, Any] | None:
        """The payload, or None when the token is forged, of another kind, or expired."""
        try:
            raw = base64.urlsafe_b64decode(token + "=" * (-len(token) % 4))
            body = json.loads(self._aead.decrypt(raw[:12], raw[12:], kind.encode()))
        except Exception:  # noqa: BLE001 - any failure means "not ours"
            return None
        return body if body.get("exp", 0) > time.time() else None


class Throttle:
    """Counts failed sign-ins in a sliding window."""

    def __init__(self, limit: int, window: float):
        self.limit = limit
        self.window = window
        self._hits: dict[str, deque[float]] = defaultdict(deque)

    def blocked(self, key: str) -> bool:
        return len(self._recent(key)) >= self.limit

    def fail(self, key: str) -> None:
        self._recent(key).append(time.monotonic())

    def _recent(self, key: str) -> deque[float]:
        hits = self._hits[key]
        while hits and hits[0] < time.monotonic() - self.window:
            hits.popleft()
        return hits


# The SDK passes these objects back to us; the extra fields never reach the client.
class Code(AuthorizationCode):
    atro_token: str
    jti: str


class Refresh(RefreshToken):
    atro_token: str


class Access(AccessToken):
    atro_token: str


class AtroOAuthProvider:
    """Implements the SDK's OAuthAuthorizationServerProvider protocol."""

    def __init__(
        self,
        *,
        http: httpx.AsyncClient,
        atropim_url: str,
        base_url: str,
        resource: str,
        sealer: Sealer,
        clients: dict[str, Client],
        timeout: float = 30.0,
    ):
        self.http = http
        self.atropim_url = atropim_url.rstrip("/")
        self.base_url = base_url.rstrip("/")
        self.issuer = self.base_url
        self.resource = resource
        self.sealer = sealer
        self.clients = clients
        self.timeout = timeout
        self._used_codes: dict[str, float] = {}
        self._alive_until: dict[bytes, float] = {}
        # AtroPIM locks an IP out after 10 failed logins a minute, and every sign-in here comes from
        # this server's IP. Stop well before that so one person guessing cannot lock out everyone.
        self._per_user = Throttle(5, 15 * 60)
        self._per_ip = Throttle(10, 15 * 60)
        self._overall = Throttle(6, 60)

    # ---- clients -------------------------------------------------------------------

    async def get_client(self, client_id: str) -> OAuthClientInformationFull | None:
        return self.clients.get(client_id)

    async def register_client(self, client_info: OAuthClientInformationFull) -> None:
        raise NotImplementedError("Clients are registered in the clients file")

    # ---- authorization -------------------------------------------------------------

    async def authorize(self, client: OAuthClientInformationFull, params: AuthorizationParams) -> str:
        if params.resource and params.resource.rstrip("/") != self.resource.rstrip("/"):
            raise AuthorizeError("invalid_target", f"This server only issues tokens for {self.resource}")
        request = {
            "c": client.client_id,
            "r": str(params.redirect_uri),
            "rx": params.redirect_uri_provided_explicitly,
            "ch": params.code_challenge,
            "st": params.state,
        }
        return f"{self.base_url}/login?{_qs(request=self.sealer.seal('login', request, LOGIN_TTL))}"

    async def login_page(self, request: Request) -> Response:
        sealed = request.query_params.get("request", "")
        login = self.sealer.open("login", sealed)
        client = login and self.clients.get(login["c"])
        if not login or not client:
            return _expired()
        return _login_page(client.client_name or client.client_id, sealed)

    async def login_submit(self, request: Request) -> Response:
        form = await request.form()
        sealed = str(form.get("request") or "")
        login = self.sealer.open("login", sealed)
        client = login and self.clients.get(login["c"])
        if not login or not client:
            return _expired()
        if "cancel" in form:
            return _redirect(construct_redirect_uri(login["r"], error="access_denied", state=login["st"], iss=self.issuer))
        username = str(form.get("username") or "").strip()
        password = str(form.get("password") or "")
        ip = request.client.host if request.client else ""
        token, error = await self.sign_in(username, password, ip)
        if error:
            return _login_page(client.client_name or client.client_id, sealed, username=username, error=error, status=401)
        code = {"c": login["c"], "r": login["r"], "rx": login["rx"], "ch": login["ch"], "u": username,
                "k": token, "jti": uuid.uuid4().hex}
        audit("sign_in", client=login["c"], user=username)
        return _redirect(construct_redirect_uri(
            login["r"], code=self.sealer.seal("code", code, CODE_TTL), state=login["st"], iss=self.issuer
        ))

    async def sign_in(self, username: str, password: str, ip: str) -> tuple[str, None] | tuple[None, str]:
        """An AtroPIM session token for these credentials, or a message for the person."""
        if not username or not password:
            return None, "Enter your AtroPIM username and password."
        user_key = username.lower()
        if self._per_user.blocked(user_key) or self._per_ip.blocked(ip) or self._overall.blocked(""):
            return None, "Too many failed sign-ins. Wait a few minutes and try again."
        try:
            res = await self.http.get(
                f"{self.atropim_url}/api/userSession",
                headers={
                    "Accept": "application/json",
                    "Authorization": basic_auth(username, password),
                    "Authorization-Token-Only": "true",
                    # Match the refresh token: an unused connection ends in AtroPIM when it would end here.
                    "Authorization-Token-Idletime": str(REFRESH_TTL // 3600),
                },
                timeout=self.timeout,
            )
        except httpx.HTTPError:
            return None, "AtroPIM is not reachable. Try again later."
        if res.is_success:
            token = (res.json() or {}).get("authorizationToken")
            return (token, None) if token else (None, "AtroPIM did not issue a session. Try again later.")
        if res.status_code == 401 and res.headers.get("Password-Expired"):
            return None, "Your AtroPIM password has expired. Change it in AtroPIM, then sign in here."
        if res.status_code == 401:
            self._per_user.fail(user_key)
            self._per_ip.fail(ip)
            self._overall.fail("")
            audit("sign_in_failed", user=username, ip=ip)
            return None, "Wrong username or password."
        if res.status_code == 403:
            return None, "Too many failed sign-ins. Wait a minute and try again."
        return None, "AtroPIM could not sign you in. Try again later."

    # ---- tokens --------------------------------------------------------------------

    async def load_authorization_code(self, client: OAuthClientInformationFull, authorization_code: str) -> Code | None:
        c = self.sealer.open("code", authorization_code)
        if not c or c["c"] != client.client_id:
            return None
        return Code(code=authorization_code, scopes=[], expires_at=c["exp"], client_id=c["c"], code_challenge=c["ch"],
                    redirect_uri=c["r"], redirect_uri_provided_explicitly=c["rx"], resource=self.resource,
                    subject=c["u"], atro_token=c["k"], jti=c["jti"])

    async def exchange_authorization_code(self, client: OAuthClientInformationFull, authorization_code: Code) -> OAuthToken:
        # Codes are single use. Sealed codes live 60 s, so remembering them that long is enough.
        now = time.time()
        self._used_codes = {j: exp for j, exp in self._used_codes.items() if exp > now}
        if authorization_code.jti in self._used_codes:
            raise TokenError("invalid_grant", "Authorization code already used")
        self._used_codes[authorization_code.jti] = authorization_code.expires_at
        return self._tokens(client.client_id, authorization_code.subject or "", authorization_code.atro_token)

    async def load_refresh_token(self, client: OAuthClientInformationFull, refresh_token: str) -> Refresh | None:
        g = self.sealer.open("refresh", refresh_token)
        if not g or g["c"] != client.client_id:
            return None
        return Refresh(token=refresh_token, client_id=g["c"], scopes=[], expires_at=g["exp"], resource=self.resource,
                       subject=g["u"], atro_token=g["k"])

    async def exchange_refresh_token(
        self, client: OAuthClientInformationFull, refresh_token: Refresh, scopes: list[str]
    ) -> OAuthToken:
        # The AtroPIM session may have ended there (logout, user deactivated): then so has this grant.
        if not await self._alive(refresh_token.atro_token):
            raise TokenError("invalid_grant", "The AtroPIM session has ended. Sign in again.")
        return self._tokens(client.client_id, refresh_token.subject or "", refresh_token.atro_token)

    async def load_access_token(self, token: str) -> Access | None:
        g = self.sealer.open("access", token)
        if not g or not await self._alive(g["k"], cache=True):
            return None
        return Access(token=token, client_id=g["c"], scopes=[], expires_at=g["exp"], resource=self.resource,
                      subject=g["u"], claims={"iss": self.issuer}, atro_token=g["k"])

    async def revoke_token(self, token: Access | Refresh) -> None:
        # Ending the AtroPIM session ends every token of this grant.
        raw = base64.b64decode(token.atro_token).decode(errors="replace").partition(":")[2]
        try:
            await self.http.post(
                f"{self.atropim_url}/api/destroyAuthToken",
                headers={"Authorization-Token": token.atro_token, "Content-Type": "application/json"},
                content=json.dumps({"token": raw}),
                timeout=self.timeout,
            )
        except httpx.HTTPError:
            pass
        self._alive_until.pop(hashlib.sha256(token.atro_token.encode()).digest(), None)
        audit("revoked", client=token.client_id, user=token.subject)

    async def revoke_endpoint(self, request: Request) -> Response:
        """RFC 7009 revocation. Replaces the SDK handler, which wrongly demands client_secret in the form
        from clients that authenticate with HTTP Basic."""
        try:
            client = await ClientAuthenticator(self).authenticate_request(request)
        except AuthenticationError as e:
            return JSONResponse({"error": "invalid_client", "error_description": e.message}, status_code=401)
        token = str((await request.form()).get("token") or "")
        if not token:
            return JSONResponse({"error": "invalid_request", "error_description": "token is required"}, status_code=400)
        found = await self.load_access_token(token) or await self.load_refresh_token(client, token)
        if found and found.client_id == client.client_id:
            await self.revoke_token(found)
        return Response(status_code=200, headers={"Cache-Control": "no-store"})

    def _tokens(self, client_id: str, user: str, atro_token: str) -> OAuthToken:
        grant = {"c": client_id, "u": user, "k": atro_token}
        return OAuthToken(
            access_token=self.sealer.seal("access", grant, ACCESS_TTL),
            token_type="Bearer",
            expires_in=ACCESS_TTL,
            refresh_token=self.sealer.seal("refresh", grant, REFRESH_TTL),
        )

    async def _alive(self, atro_token: str, cache: bool = False) -> bool:
        """Whether the AtroPIM session still works. A dead one makes us answer 401, so the client
        refreshes, gets invalid_grant and asks the person to sign in again."""
        key = hashlib.sha256(atro_token.encode()).digest()
        now = time.monotonic()
        if cache and self._alive_until.get(key, 0) > now:
            return True
        alive = await self._check(atro_token)
        if len(self._alive_until) > 10_000:
            self._alive_until = {k: t for k, t in self._alive_until.items() if t > now}
        if alive:
            self._alive_until[key] = now + ALIVE_TTL
        else:
            self._alive_until.pop(key, None)
        return alive

    async def _check(self, atro_token: str) -> bool:
        try:
            res = await self.http.get(f"{self.atropim_url}/api/", headers={"Authorization-Token": atro_token},
                                      timeout=self.timeout)
        except httpx.HTTPError:
            return True  # Unreachable is not revoked; the next tool call reports the outage.
        return res.status_code != 401


def new_key() -> str:
    return secrets.token_urlsafe(48)


def audit(event: str, **fields: Any) -> None:
    log.info(json.dumps({"event": event, **{k: v for k, v in fields.items() if v is not None}}))


def _qs(**params: str) -> str:
    from urllib.parse import urlencode

    return urlencode(params)


_SECURITY_HEADERS = {
    "Cache-Control": "no-store",
    "Content-Security-Policy": "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'",
    "X-Frame-Options": "DENY",
    "Referrer-Policy": "no-referrer",
}


def _redirect(url: str) -> Response:
    return RedirectResponse(url, status_code=302, headers={"Cache-Control": "no-store"})


def _expired() -> Response:
    return PlainTextResponse("This sign-in page has expired. Start again from your app.", status_code=400,
                             headers=_SECURITY_HEADERS)


def _login_page(client: str, sealed: str, *, username: str = "", error: str | None = None, status: int = 200) -> Response:
    e = html.escape
    error_html = f'<p class="error" role="alert">{e(error)}</p>' if error else ""
    focus_user, focus_pass = ("", " autofocus") if username else (" autofocus", "")
    body = f"""<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in to AtroPIM</title>
<style>
body{{font:15px/1.5 system-ui,sans-serif;background:#f4f5f7;color:#1d2433;margin:0;display:grid;place-items:center;min-height:100vh}}
form{{background:#fff;padding:2rem;border-radius:8px;box-shadow:0 1px 4px #0002;width:min(22rem,90vw)}}
h1{{font-size:1.25rem;margin:0 0 .5rem}}p{{margin:0 0 1.25rem;color:#4a5468}}
label{{display:block;font-weight:600;margin:.75rem 0 .25rem}}
input{{width:100%;box-sizing:border-box;padding:.5rem;border:1px solid #c5cad3;border-radius:4px;font:inherit}}
.error{{color:#b42318;background:#fef3f2;padding:.5rem .75rem;border-radius:4px}}
.buttons{{display:flex;flex-direction:row-reverse;gap:.5rem;margin-top:1.25rem}}
button{{flex:1;padding:.6rem;border-radius:4px;font:inherit;cursor:pointer;border:1px solid #c5cad3;background:#fff}}
button[name=allow]{{background:#1d4ed8;border-color:#1d4ed8;color:#fff}}
</style></head><body>
<form method="post" action="login">
<h1>Sign in to AtroPIM</h1>
<p><strong>{e(client)}</strong> will work in AtroPIM as you, with your permissions.</p>
{error_html}
<input type="hidden" name="request" value="{e(sealed)}">
<label for="username">Username</label>
<input id="username" name="username" autocomplete="username" required value="{e(username)}"{focus_user}>
<label for="password">Password</label>
<input id="password" name="password" type="password" autocomplete="current-password" required{focus_pass}>
<div class="buttons"><button name="allow">Allow</button><button name="cancel" formnovalidate>Cancel</button></div>
</form></body></html>"""
    return HTMLResponse(body, status_code=status, headers=_SECURITY_HEADERS)
