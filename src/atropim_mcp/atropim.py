"""Thin async client for the AtroCore REST API (``/api/*``)."""

from __future__ import annotations

import base64
import hashlib
import json
import time
from typing import Any, Literal
from urllib.parse import urlencode

import httpx

ErrorCode = Literal[
    "AUTH_FAILED", "FORBIDDEN", "NOT_FOUND", "INVALID_REQUEST", "UNAVAILABLE", "TIMEOUT", "TOOL_NOT_ALLOWED"
]

METADATA_TTL = 300.0
_metadata_cache: dict[str, tuple[float, dict[str, Any]]] = {}


class AtroError(Exception):
    def __init__(self, code: ErrorCode, message: str, status: int | None = None):
        super().__init__(message)
        self.code = code
        self.message = message
        self.status = status

    def __str__(self) -> str:
        return f"{self.code}: {self.message}"


def to_query_string(params: dict[str, Any]) -> str:
    """Serialise nested values the way PHP parses them: ``where[0][value][0]=a``."""
    pairs: list[tuple[str, str]] = []

    def walk(key: str, value: Any) -> None:
        if value is None:
            return
        if isinstance(value, (list, tuple)):
            for i, v in enumerate(value):
                walk(f"{key}[{i}]", v)
        elif isinstance(value, dict):
            for k, v in value.items():
                walk(f"{key}[{k}]", v)
        elif isinstance(value, bool):
            pairs.append((key, "true" if value else "false"))
        else:
            pairs.append((key, str(value)))

    for k, v in params.items():
        walk(k, v)
    return urlencode(pairs)


def _status_code(status: int) -> ErrorCode:
    if status == 401:
        return "AUTH_FAILED"
    if status == 403:
        return "FORBIDDEN"
    if status == 404:
        return "NOT_FOUND"
    if status >= 500:
        return "UNAVAILABLE"
    return "INVALID_REQUEST"


def basic_auth(username: str, password: str) -> str:
    return "Basic " + base64.b64encode(f"{username}:{password}".encode()).decode()


class AtroClient:
    """One AtroPIM identity: a session token, or credentials to obtain and renew one."""

    def __init__(
        self,
        http: httpx.AsyncClient,
        url: str,
        *,
        token: str | None = None,
        username: str | None = None,
        password: str | None = None,
        timeout: float = 30.0,
    ):
        self._http = http
        self.url = url.rstrip("/")
        self.token = token
        self._username = username
        self._password = password
        self._timeout = timeout

    async def request(
        self,
        method: str,
        path: str,
        *,
        query: dict[str, Any] | None = None,
        body: Any = None,
        headers: dict[str, str] | None = None,
    ) -> Any:
        if not self.token:
            await self._login()
        try:
            return await self._send(method, path, query, body, headers)
        except AtroError as e:
            # Session tokens expire; log in again once when we hold credentials.
            if e.code == "AUTH_FAILED" and self._username and self._password:
                await self._login()
                return await self._send(method, path, query, body, headers)
            raise

    async def get(self, path: str, query: dict[str, Any] | None = None, headers: dict[str, str] | None = None) -> Any:
        return await self.request("GET", path, query=query, headers=headers)

    async def metadata(self) -> dict[str, Any]:
        """Instance metadata, cached per identity: it reflects the user's access."""
        key = hashlib.sha256(f"{self.url}|{self.token or self._username}".encode()).hexdigest()
        now = time.monotonic()
        hit = _metadata_cache.get(key)
        if hit and now - hit[0] < METADATA_TTL:
            return hit[1]
        value = await self.get("/metadata")
        for k in [k for k, (at, _) in _metadata_cache.items() if now - at >= METADATA_TTL]:
            del _metadata_cache[k]
        _metadata_cache[key] = (now, value)
        return value

    async def _login(self) -> None:
        if not (self._username and self._password):
            raise AtroError("AUTH_FAILED", "No AtroPIM credentials configured")
        res = await self._send(
            "GET",
            "/userSession",
            None,
            None,
            {"Authorization": basic_auth(self._username, self._password), "Authorization-Token-Only": "true"},
            auth=False,
        )
        token = (res or {}).get("authorizationToken")
        if not token:
            raise AtroError("AUTH_FAILED", "Login returned no token")
        self.token = token

    async def _send(
        self,
        method: str,
        path: str,
        query: dict[str, Any] | None,
        body: Any,
        headers: dict[str, str] | None,
        *,
        auth: bool = True,
    ) -> Any:
        qs = to_query_string(query) if query else ""
        url = f"{self.url}/api{path}{'?' + qs if qs else ''}"
        h = {"Accept": "application/json", **(headers or {})}
        if auth and self.token:
            h["Authorization-Token"] = self.token
        content = None
        if body is not None:
            h["Content-Type"] = "application/json"
            content = json.dumps(body)
        try:
            res = await self._http.request(method, url, headers=h, content=content, timeout=self._timeout)
        except httpx.TimeoutException:
            raise AtroError("TIMEOUT", f"{method} {path} timed out") from None
        except httpx.HTTPError as e:
            raise AtroError("UNAVAILABLE", f"{method} {path} failed: {e}") from None

        if res.status_code == 304:  # AtroCore: PATCH with no changes
            return None
        if res.is_error:
            # httpx decodes headers as latin-1; AtroCore writes UTF-8 into X-Status-Reason.
            raw = res.headers.get("X-Status-Reason", "")
            reason = raw.encode("latin-1", "replace").decode("utf-8", "replace") or res.text[:500] or res.reason_phrase
            raise AtroError(_status_code(res.status_code), f"{method} {path}: {reason}", res.status_code)
        if not res.content:
            return None
        try:
            return res.json()
        except ValueError:
            raise AtroError("UNAVAILABLE", f"{method} {path}: non-JSON response", res.status_code) from None
