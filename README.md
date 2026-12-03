# AtroPIM MCP Server

An [AtroCore](https://github.com/atrocore/atrocore) module that turns an
[AtroPIM](https://www.atropim.com) instance into a
[Model Context Protocol](https://modelcontextprotocol.io) server. AI apps such as
Claude, ChatGPT, Cursor or your own agents connect to `https://<your-atropim>/api/mcp`,
sign in with their AtroPIM account, and can then search, read and update products,
categories, files and any other entity, with that person's permissions.

- Nothing to host: the server runs inside AtroPIM. Sign-in is AtroPIM's own login.
- OAuth 2.1 with PKCE, discovery metadata and refresh-token rotation, so MCP clients connect with just the URL.
- Scopes limit what each app may do. People pick them when they connect an app, and AtroPIM roles still apply.
- Connections last as long as the user's role allows (90 days by default) and can be revoked any time.
- Works with any entity, including custom ones, by reading the instance metadata.
- Results are compacted for LLM context and carry `deepLink` URLs into the AtroPIM UI.

Tested with AtroCore 2.3 and AtroPIM 1.16.

## Installing

Add the module to the AtroPIM `composer.json` and update:

```sh
php composer.phar require sthalatech/atropim-mcpserver
```

Or, from a checkout, add a path repository:

```json
"repositories": [
  { "type": "path", "url": "/opt/addons/atropim-mcpserver", "options": { "symlink": true } }
]
```

The install creates the `mcp_client` and `mcp_connection` tables and the `mcpMaxDays`
field on roles. AtroPIM must be reachable over https for OAuth clients. If the public
address differs from what AtroPIM sees (reverse proxy without `X-Forwarded-*` headers),
set **Public URL** under Administration → MCP Server → MCP Server Settings.

## Connecting an app

**Apps that support MCP sign-in** (Claude, ChatGPT, Cursor, VS Code, MCP Inspector, ...):
add a remote MCP server with the address `https://<your-atropim>/api/mcp`. The app opens
AtroPIM, you log in if needed, choose what the app may do and for how long, and return
to the app.

The app needs an MCP client registered in AtroPIM (Administration → MCP Server → MCP Clients) with
its redirect URI, unless an administrator allows apps to register themselves
(Administration → MCP Server → MCP Server Settings → *Allow apps to register themselves*). Many desktop
clients rely on self-registration; self-registered apps carry a warning on the consent
page.

**Other apps**: create a personal token on your profile (user menu → your name → *MCP connections* tab) and send it as
`Authorization: Bearer <token>` to the same address. It is shown once.

Everyone manages their own connections on their profile, in the *MCP connections* tab. Administrators
see and revoke everyone's under Administration → MCP Server → MCP Connections. Only administrators
can open MCP connection and client records; other users reach only their own connections, through
the profile tab. Disconnecting ends the app's
access at once.

### Registering a client

Administration → MCP Server → MCP Clients → Create: give the name, the exact redirect URIs (one per
line) and the scopes the app may ask for. Save, then press **New client secret** for a
confidential client; leave it without a secret for a public client (PKCE only).

| Endpoint | URL |
| --- | --- |
| MCP | `{site}/api/mcp` |
| Protected resource metadata | `{site}/api/mcp/.well-known/oauth-protected-resource` |
| Authorization server metadata | `{site}/api/mcp/.well-known/oauth-authorization-server` (also `openid-configuration`) |
| Authorize | `{site}/api/mcp/authorize` |
| Token | `{site}/api/mcp/token` (`client_secret_basic`, `client_secret_post` or `none` with PKCE) |
| Revoke | `{site}/api/mcp/revoke` |
| Register (when enabled) | `{site}/api/mcp/register` |

The issuer is `{site}/api/mcp`. Unauthenticated MCP requests get `401` with a
`WWW-Authenticate: Bearer resource_metadata="…", scope="catalog-read"` header, which is
how clients discover the rest. Standard MCP clients therefore ask for read access only;
the consent page offers every scope the client is allowed, and the person ticks the ones
the app needs. A client may also request more scopes itself. Discovery, token, revoke and
register endpoints allow cross-origin requests for browser-based clients. Access tokens last one hour; refresh tokens rotate on every use and stop
working when the connection expires or is revoked.

### Connection lifetime

| Who | Longest connection |
| --- | --- |
| Administrators | Unlimited, while *Admins may connect without expiry* is on |
| Users with roles that set *MCP max connection days* | The longest of those roles (0 = unlimited) |
| Everyone else | *Default max connection days* (90) |

The person connecting picks any lifetime up to that. Each connection runs on its own
AtroPIM auth token, named `MCP: <connection>`, which is removed when the connection ends.

## Scopes

An app only sees the tools its scopes can use, and each call is checked against the
entity it touches. AtroPIM roles still apply on top. `catalog-read` is always included.

| Scope | For | Grants |
| --- | --- | --- |
| `catalog-read` | Anyone answering catalog questions | Read catalog and reference entities |
| `product-enrichment` | Content writers, enrichment agents | Edit fields and attribute values of products (and other entities with attributes); run record actions such as workflow transitions |
| `assets` | DAM and creative teams | Upload and share files, edit files and folders, attach files to records, set file fields such as the main image |
| `catalog-management` | Category and merchandising managers | Create, edit and link catalog records; run record actions |
| `bulk-data` | Data stewards, integrations | Bulk upsert, mass update, background job status |
| `admin` | Administrators | Everything, including deletion, the data model and system entities. Only administrators can grant it. |

Entities fall into three kinds, derived from the instance metadata:

- **catalog**: business data, including custom entities: Product, Category, Brand, Channel, File, ...
- **reference**: the data model: Attribute, Classification, Unit, Measure, ... Readable by all, writable by `admin`.
- **system**: users, teams, roles, jobs, feeds, workflow definitions and other configuration. `admin` only.

Sessions and credentials (`AuthToken`, `AuthLogRecord`, `Connection`, `McpClient`,
`McpConnection`) are refused for every scope, `admin` included.

A call outside the granted scopes fails with `TOOL_NOT_ALLOWED` and names the scopes that would allow it.

## Tools

| Tool | Scopes |
| --- | --- |
| `list_entities`, `describe_entity`, `search_records`, `global_search`, `get_record`, `list_related_records`, `get_attribute_values` | catalog-read |
| `update_record` | product-enrichment, assets (file fields, files, folders), catalog-management |
| `set_attribute_values` | product-enrichment, catalog-management |
| `list_record_actions`, `run_record_action` | product-enrichment, catalog-management |
| `create_record` | catalog-management, assets (folders) |
| `link_records`, `unlink_records` | catalog-management, assets (files only) |
| `upload_file_from_url`, `share_file` | assets |
| `upsert_records`, `mass_update_records`, `get_job` | bulk-data |
| `delete_record` | admin |

`admin` can use every tool on every entity. Tool annotations (`readOnlyHint`,
`destructiveHint`) are set so clients can ask for confirmation before changes.

### Record actions

`list_record_actions` returns the actions AtroPIM offers on a record in its
current state, and `run_record_action` runs one. These are AtroCore's
configurable actions, so the agent gets whatever the instance defines, such as
transitions from [atropim-workflow](https://github.com/sthalatech/atropim-workflow).
AtroPIM validates every run. A blocked transition returns the reason, e.g.
`Cannot move to Shortlisted. Fill in the NPD section — Owner.`. Actions that
need an interactive dialog (email, preview, suggest value) are not listed.

`search_records` and `list_related_records` return:

```json
{
  "total_count": 107,
  "count": 20,
  "offset": 0,
  "has_more": true,
  "next_offset": 20,
  "listLink": "https://pim.example.com/#Product",
  "items": [
    { "id": "019fe278…", "name": "Brass Pendant", "deepLink": "https://pim.example.com/#Product/view/019fe278…" }
  ]
}
```

Filters use AtroCore's `where` syntax, e.g.
`[{"type": "equals", "attribute": "status", "value": "ready"}]`. See
[Advanced data querying](https://help.atrocore.com/developer-guide/understanding-atrocore/select-manager)
for all operators.


## Errors

Failed calls return an MCP tool error whose text starts with a code:

| Code | Meaning |
| --- | --- |
| `TOOL_NOT_ALLOWED` | No granted scope allows the action |
| `FORBIDDEN` | The user's AtroPIM role does not allow the action |
| `NOT_FOUND` | Unknown entity, relation or record |
| `INVALID_REQUEST` | Bad arguments, or AtroPIM rejected the input; the message says why |
| `AUTH_FAILED` | The session behind the connection is no longer valid |
| `UNAVAILABLE` | AtroPIM failed to complete the call; details are in the AtroPIM log |

## Development

Tools are defined in `app/Resources/mcp/tools.json` and implemented in `app/Core/Tools.php`.
Each tool call runs as in-process AtroCore API requests under the connection's user, so
ACL, validation and hooks behave exactly as in the UI.

Live smoke test against an instance with the module installed (creates and removes its own
connections and a test brand):

```sh
ATROPIM_URL=http://localhost:8000 ATROPIM_AUTH='admin:<session token>' python3 tests/smoke.py
```

After changing metadata, run `php console.php clear cache`; after adding entity fields,
check `php console.php sql diff --show` reports no changes. Do not run `composer update`
under `timeout` or similar wrappers: AtroCore's post-update step reuses the parent
process binary to call `console.php`, and translation refresh then silently fails.

Issues and pull requests are welcome.

## License

[GPL-3.0](LICENSE.txt), like AtroCore.
