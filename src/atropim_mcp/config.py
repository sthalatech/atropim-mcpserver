from __future__ import annotations

import os
import sys
from dataclasses import dataclass
from typing import Literal

from .groups import parse_groups


@dataclass(frozen=True)
class Config:
    url: str
    public_url: str
    token: str | None
    username: str | None
    password: str | None
    timeout: float
    groups: frozenset[str]
    transport: Literal["stdio", "http"]
    host: str
    port: int
    # OAuth (HTTP only): this server's public https URL, clients file and token key.
    base_url: str | None
    clients_file: str | None
    token_key: str | None

    @property
    def oauth(self) -> bool:
        return self.transport == "http" and self.base_url is not None

    @property
    def has_identity(self) -> bool:
        return bool(self.token or (self.username and self.password))


def load_config(env: dict[str, str] | None = None, argv: list[str] | None = None) -> Config:
    env = dict(os.environ) if env is None else env
    argv = sys.argv[1:] if argv is None else argv

    def get(name: str) -> str | None:
        return env.get(name) or None

    url = get("ATROPIM_URL")
    if not url:
        raise ValueError("ATROPIM_URL is required")
    transport: Literal["stdio", "http"] = "http" if "--http" in argv or get("MCP_TRANSPORT") == "http" else "stdio"
    base_url = get("MCP_BASE_URL")
    cfg = Config(
        url=url.rstrip("/"),
        public_url=(get("ATROPIM_PUBLIC_URL") or url).rstrip("/"),
        token=get("ATROPIM_TOKEN"),
        username=get("ATROPIM_USERNAME"),
        password=get("ATROPIM_PASSWORD"),
        timeout=float(get("ATROPIM_TIMEOUT") or 30),
        groups=parse_groups(get("ATROPIM_TOOL_GROUPS")),
        transport=transport,
        host=get("MCP_HOST") or "127.0.0.1",
        port=int(get("MCP_PORT") or 3000),
        base_url=base_url.rstrip("/") if base_url else None,
        clients_file=get("MCP_CLIENTS_FILE"),
        token_key=get("MCP_TOKEN_KEY"),
    )
    if cfg.oauth:
        if not cfg.base_url.startswith("https://") and not cfg.base_url.startswith("http://localhost"):
            raise ValueError("MCP_BASE_URL must be an https URL")
        if not cfg.clients_file or not cfg.token_key:
            raise ValueError("MCP_BASE_URL needs MCP_CLIENTS_FILE and MCP_TOKEN_KEY")
        if cfg.has_identity:
            raise ValueError("With OAuth every call runs as the signed-in person: unset ATROPIM_TOKEN/USERNAME/PASSWORD")
    elif not cfg.has_identity:
        raise ValueError("Set ATROPIM_TOKEN, or ATROPIM_USERNAME and ATROPIM_PASSWORD (or MCP_BASE_URL for OAuth)")
    return cfg
