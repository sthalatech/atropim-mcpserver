# AtroPIM MCP Server

A [Model Context Protocol](https://modelcontextprotocol.io) server for
[AtroPIM](https://www.atropim.com) and other [AtroCore](https://github.com/atrocore/atrocore)
applications. It lets AI agents search, read and update products, categories,
files and any other entity through the AtroCore REST API, as the authenticated user.

- Works with any entity, including custom ones, by reading the instance metadata.
- Tools are grouped into toolsets. Only read tools are enabled by default.
- Results are compacted for LLM context and carry `deepLink` URLs into the AtroPIM UI.
- Runs over stdio or Streamable HTTP. Over HTTP, each caller uses their own AtroPIM token.

Tested with AtroCore 2.3 and AtroPIM 1.16. Requires Node.js 20 or later.

## Tools

| Toolset | Tool | Description |
| --- | --- | --- |
| `read` | `list_entities` | Entity types visible to the user |
| | `describe_entity` | Fields, types, enum options and relations of an entity |
| | `search_records` | Keyword and filter search with paging |
| | `global_search` | Search across all entities with global search enabled |
| | `get_record` | One record, optionally with attribute values inlined |
| | `list_related_records` | Records linked through a relation |
| | `get_attribute_values` | Attribute values of a record, with attribute names |
| `write` | `create_record` | Create a record |
| | `update_record` | Update fields of a record |
| | `upsert_records` | Create or update up to 100 records in one call |
| | `set_attribute_values` | Create or update attribute values of a record |
| | `link_records` / `unlink_records` | Add or remove relation links |
| `files` | `upload_file_from_url` | Create a File from a URL |
| | `share_file` | Create a public URL for a File |
| `delete` | `delete_record` | Delete a record |

Select toolsets with `ATROPIM_TOOLSETS`, e.g. `read,write` or `all`. `read` is
always included. Tool annotations (`readOnlyHint`, `destructiveHint`) are set so
clients can ask for confirmation before changes.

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
| `ATROPIM_TOOLSETS` | `read` | Comma-separated toolsets, or `all` |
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
        "ATROPIM_TOOLSETS": "read"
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
| `FORBIDDEN` | The user's role does not allow the action |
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
