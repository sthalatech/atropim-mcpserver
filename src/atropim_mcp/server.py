from __future__ import annotations

from importlib.metadata import PackageNotFoundError, version
from typing import Any
from urllib.parse import urlparse

import httpx
from mcp.server.auth.middleware.auth_context import get_access_token
from mcp.server.auth.settings import AuthSettings, ClientRegistrationOptions, RevocationOptions
from mcp.server.mcpserver import MCPServer
from mcp.server.transport_security import TransportSecuritySettings
from starlette.applications import Starlette
from starlette.requests import Request
from starlette.responses import PlainTextResponse
from starlette.routing import Route, request_response

from .atropim import AtroClient, AtroError
from .config import Config
from .groups import GROUP_INFO, GROUPS, Policy
from .oauth import Access, AtroOAuthProvider, Sealer, load_clients
from .tools import TOOL_OPS, Session, register_tools

try:
    VERSION = version("atropim-mcp-server")
except PackageNotFoundError:  # running from a source checkout
    VERSION = "0.0.0"

INSTRUCTIONS = """Tools for an AtroPIM / AtroCore product information system.
Typical flow: list_entities -> describe_entity -> search_records -> get_record / get_attribute_values.
Every call runs with the permissions of the signed-in AtroPIM user, limited by the enabled tool groups.
Results carry deepLink URLs; give them to the user so they can open the record in AtroPIM.
Enabled tool groups:
"""


class AtroMCP(MCPServer):
    """Lists only the tools the calling client's tool groups can use."""

    def __init__(self, *args: Any, policy_for_caller: Any, **kwargs: Any):
        super().__init__(*args, **kwargs)
        self.oauth_provider = kwargs.get("auth_server_provider")
        self._policy_for_caller = policy_for_caller

    async def list_tools(self):  # type: ignore[override]
        policy: Policy = self._policy_for_caller()
        return [t for t in await super().list_tools() if policy.offers(TOOL_OPS[t.name])]


def create_server(config: Config, http: httpx.AsyncClient | None = None) -> AtroMCP:
    http = http or httpx.AsyncClient()
    offered = Policy(config.groups)
    provider: AtroOAuthProvider | None = None
    auth: AuthSettings | None = None

    if config.oauth:
        assert config.base_url and config.clients_file and config.token_key
        resource = f"{config.base_url}/mcp"
        clients = load_clients(config.clients_file)
        provider = AtroOAuthProvider(http=http, atropim_url=config.url, base_url=config.base_url, resource=resource,
                                     sealer=Sealer(config.token_key), clients=clients, timeout=config.timeout)
        auth = AuthSettings(
            issuer_url=config.base_url,
            resource_server_url=resource,
            validate_token_resource=True,
            client_registration_options=ClientRegistrationOptions(enabled=False),
            revocation_options=RevocationOptions(enabled=True),
        )

        def caller_policy() -> Policy:
            token = get_access_token()
            client = clients.get(token.client_id) if token else None
            if client is None or client.groups is None:
                return offered
            return Policy(offered.groups & client.groups)

        async def resolve() -> Session:
            token = get_access_token()
            if not isinstance(token, Access):
                raise AtroError("AUTH_FAILED", "Not signed in")
            client = AtroClient(http, config.url, token=token.atro_token, timeout=config.timeout)
            return Session(client, config.public_url, caller_policy())
    else:
        shared = AtroClient(http, config.url, token=config.token, username=config.username,
                            password=config.password, timeout=config.timeout)
        session = Session(shared, config.public_url, offered)

        def caller_policy() -> Policy:
            return offered

        async def resolve() -> Session:
            return session

    groups = "\n".join(f"- {g}: {GROUP_INFO[g]}" for g in GROUPS if g in config.groups)
    server = AtroMCP(
        "atropim",
        version=VERSION,
        instructions=INSTRUCTIONS + groups,
        auth_server_provider=provider,
        auth=auth,
        policy_for_caller=caller_policy,
    )
    register_tools(server, resolve, offered)

    if provider:
        server.custom_route("/login", methods=["GET"])(provider.login_page)
        server.custom_route("/login", methods=["POST"])(provider.login_submit)

    @server.custom_route("/healthz", methods=["GET"])
    async def healthz(_: Request) -> PlainTextResponse:
        return PlainTextResponse("ok")

    return server


def create_app(config: Config, http: httpx.AsyncClient | None = None) -> Starlette:
    server = create_server(config, http)
    provider = server.oauth_provider
    hosts = ["127.0.0.1:*", "localhost:*"]
    origins: list[str] = []
    if config.base_url:
        hosts.append(urlparse(config.base_url).netloc)
        origins.append(config.base_url)
    app = server.streamable_http_app(
        stateless_http=True,
        json_response=True,
        host=config.host,
        transport_security=TransportSecuritySettings(allowed_hosts=hosts, allowed_origins=origins),
    )
    if isinstance(provider, AtroOAuthProvider):
        for route in app.routes:
            if isinstance(route, Route) and route.path == "/revoke":
                route.app = request_response(provider.revoke_endpoint)
    return app
