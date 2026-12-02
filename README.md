# AtroPIM MCP Server

A [Model Context Protocol](https://modelcontextprotocol.io) server for
[AtroPIM](https://www.atropim.com) and other [AtroCore](https://github.com/atrocore/atrocore)
applications. It lets AI agents search, read and update products, categories,
files and any other entity through the AtroCore REST API, as the authenticated user.

- Works with any entity, including custom ones, by reading the instance metadata.
- Tools are organised into business tool groups. Only `catalog-read` is enabled by default.
- Results are compacted for LLM context and carry `deepLink` URLs into the AtroPIM UI.
- Runs over stdio or Streamable HTTP. Over HTTP, each caller uses their own AtroPIM token.

Tested with AtroCore 2.3 and AtroPIM 1.16. Requires Node.js 20 or later.

## Tool groups

Enable groups with `ATROPIM_TOOL_GROUPS`, e.g. `product-enrichment,assets` or `all`.
`catalog-read` is always included. An agent only sees the tools its groups can
use, and each call is checked against the entity it touches. AtroPIM roles still
apply on top.

| Group | For | Grants |
| --- | --- | --- |
| `catalog-read` | Anyone answering catalog questions | Read catalog and reference entities |
| `product-enrichment` | Content writers, enrichment agents | Edit fields and attribute values of products (and other entities with attributes); run record actions such as workflow transitions |
| `assets` | DAM and creative teams | Upload and share files, edit files and folders, attach files to records, set file fields such as the main image |
| `catalog-management` | Category and merchandising managers | Create, edit and link catalog records; run record actions |
| `bulk-data` | Data stewards, integrations | Bulk upsert, mass update, background job status |
| `admin` | Administrators | Everything, including deletion, the data model and system entities |

Entities fall into three kinds, derived from the instance metadata:

- **catalog**: business data, including custom entities: Product, Category, Brand, Channel, File, ...
- **reference**: the data model: Attribute, Classification, Unit, Measure, ... Readable by all, writable by `admin`.
- **system**: users, teams, roles, auth tokens, jobs, feeds, workflow definitions and other configuration. `admin` only.

A call outside the enabled groups fails with `TOOL_NOT_ALLOWED` and names the groups that would allow it.

## Tools

| Tool | Groups |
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

## Authentication

Create a dedicated AtroPIM user with a role that grants only what the agent
needs. Every call runs with that user's permissions.

The server accepts either:

- `ATROPIM_TOKEN`: an AtroCore `Authorization-Token` value. Get one with
  ```sh
  curl -u 'user:password' -H 'Authorization-Token-Only: true' https://pim.example.com/api/userSession
  ```
- `ATROPIM_USERNAME` and `ATROPIM_PASSWORD`: the server logs in and renews the
  session when it expires.

## Configuration

| Variable | Default | Description |
| --- | --- | --- |
| `ATROPIM_URL` | required | Base URL of the instance, e.g. `https://pim.example.com` |
| `ATROPIM_TOKEN` | | Authorization token (see above) |
| `ATROPIM_USERNAME`, `ATROPIM_PASSWORD` | | Credentials, used when no token is set |
| `ATROPIM_TOOL_GROUPS` | `catalog-read` | Comma-separated tool groups, or `all` |
| `ATROPIM_PUBLIC_URL` | `ATROPIM_URL` | Base URL for deep links, if users reach the UI on a different address |
| `ATROPIM_TIMEOUT_MS` | `30000` | Per-request timeout |
| `MCP_TRANSPORT` | `stdio` | `stdio` or `http` (same as `--http`) |
| `MCP_HOST` | `127.0.0.1` | HTTP bind address |
| `MCP_PORT` | `3000` | HTTP port |

## Usage

### stdio (Claude Desktop, Claude Code, Cursor, VS Code)

```json
{
  "mcpServers": {
    "atropim": {
      "command": "npx",
      "args": ["-y", "github:sthalatech/atropim-mcpserver"],
      "env": {
        "ATROPIM_URL": "https://pim.example.com",
        "ATROPIM_TOKEN": "…",
        "ATROPIM_TOOL_GROUPS": "catalog-read"
      }
    }
  }
}
```

Claude Code:

```sh
claude mcp add atropim -e ATROPIM_URL=https://pim.example.com -e ATROPIM_TOKEN=… \
  -- npx -y github:sthalatech/atropim-mcpserver
```

### Streamable HTTP

```sh
ATROPIM_URL=https://pim.example.com npx -y github:sthalatech/atropim-mcpserver --http
# or
docker build -t atropim-mcp-server .
docker run -p 3000:3000 -e ATROPIM_URL=https://pim.example.com atropim-mcp-server
```

The endpoint is `http://host:3000/mcp`; `GET /healthz` returns `ok`. Clients send
their own AtroPIM token as `Authorization: Bearer <token>`, so two users of one
server see only what their AtroPIM roles allow. If `ATROPIM_TOKEN` or credentials
are also set, requests without a bearer token run as that identity; leave them
unset on shared deployments. The server does not terminate TLS; put it behind a
reverse proxy when it is not on localhost.

## Errors

Failed calls return an MCP tool error whose text starts with a code:

| Code | Meaning |
| --- | --- |
| `AUTH_FAILED` | Token missing, invalid or expired |
| `TOOL_NOT_ALLOWED` | No enabled tool group allows the action |
| `FORBIDDEN` | The user's AtroPIM role does not allow the action |
| `NOT_FOUND` | Unknown entity, relation or record |
| `INVALID_REQUEST` | AtroPIM rejected the input; the message says why |
| `UNAVAILABLE` | AtroPIM unreachable or returned a server error |
| `TIMEOUT` | No response within `ATROPIM_TIMEOUT_MS` |

## Development

```sh
npm install
npm test            # type-check and run unit tests
npm run build       # compile to dist/
ATROPIM_URL=… ATROPIM_TOKEN=… npx @modelcontextprotocol/inspector node dist/index.js
```

Issues and pull requests are welcome. Please include tests for behaviour changes.

## License

[MIT](LICENSE)
