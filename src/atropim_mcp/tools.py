"""The MCP tools. Each call resolves the caller's AtroPIM identity and checks the tool groups."""

import inspect
import json
from collections.abc import Awaitable, Callable
from dataclasses import dataclass
from typing import Annotated, Any
from urllib.parse import quote

from mcp.server.mcpserver import MCPServer
from mcp_types import CallToolResult, TextContent, ToolAnnotations
from pydantic import Field

from .atropim import AtroClient, AtroError
from .format import compact, list_link, page, record_link
from .groups import EntityInfo, Op, Policy, Request, classify, is_secret

Rec = dict[str, Any]


@dataclass
class Session:
    """Who is calling: their AtroPIM client and the tool groups their client may use."""

    client: AtroClient
    public_url: str
    policy: Policy


Resolver = Callable[[], Awaitable[Session]]

# ---- argument types ---------------------------------------------------------

Entity = Annotated[
    str,
    Field(
        pattern=r"^[A-Z][A-Za-z0-9]*$",
        description="Entity type, e.g. Product, Category, Brand, File. Use list_entities to discover.",
    ),
]
Id = Annotated[str, Field(min_length=1, max_length=64, description="Record ID")]
Limit = Annotated[int, Field(ge=1, le=100, description="Page size (1-100)")]
Offset = Annotated[int, Field(ge=0, description="Records to skip; use next_offset from the previous page")]
Select = Annotated[
    list[str] | None, Field(description="Fields to return. Defaults to a compact set; see describe_entity.")
]
SortBy = Annotated[str | None, Field(description="Field to sort by")]
Asc = Annotated[bool | None, Field(description="Ascending sort (default false when sortBy is set)")]
Language = Annotated[str | None, Field(description="Locale for multilingual fields, e.g. de_DE")]
Relation = Annotated[str, Field(description="Relation name from describe_entity, e.g. categories")]
Data = dict[str, Any]
Where = Annotated[
    list[dict[str, Any]] | None,
    Field(
        description="AtroCore filter conditions, ANDed. Each item: {type, attribute, value}. Types: equals, "
        "notEquals, like (use % wildcards), in, notIn, isNull, isNotNull, greaterThan, lessThan, between, "
        "linkedWith, isTrue, isFalse, or, and. "
        'Example: [{"type":"equals","attribute":"status","value":"ready"}]. '
        'Add "isAttribute":true to filter by attribute ID.'
    ),
]
Ids = Annotated[list[str], Field(min_length=1, max_length=100)]

READ = ToolAnnotations(read_only_hint=True, open_world_hint=False)
WRITE = ToolAnnotations(read_only_hint=False, destructive_hint=False, open_world_hint=False)
OVERWRITE = ToolAnnotations(read_only_hint=False, destructive_hint=True, idempotent_hint=True, open_world_hint=False)

# ---- access -----------------------------------------------------------------

TEXT_TYPES = {"varchar", "text", "wysiwyg", "email", "url", "markdown"}
HIDDEN_TYPES = {"jsonObject", "jsonArray"}
# Record actions that need an interactive UI (dialogs, previews).
UI_ACTIONS = {"email", "previewTemplate", "suggestValue"}


async def resolve(s: Session, name: str) -> tuple[EntityInfo, Rec]:
    meta = await s.client.metadata()
    scope = meta.get("scopes", {}).get(name)
    defs = meta.get("entityDefs", {}).get(name)
    if not scope or not scope.get("entity") or not defs:
        raise AtroError("NOT_FOUND", f'Unknown entity "{name}"')
    return EntityInfo(name, classify(name, scope), scope.get("hasAttribute") is True), defs


def field_type(defs: Rec, key: str) -> str | None:
    fields = defs.get("fields") or {}
    f = fields.get(key)
    if f is None:
        for suffix in ("Ids", "Id", "Names", "Name"):
            if key.endswith(suffix) and key[: -len(suffix)] in fields:
                f = fields[key[: -len(suffix)]]
                break
    return str(f.get("type")) if f else None


async def guard(s: Session, op: Op, name: str, *, data: Rec | None = None, target: str | None = None) -> Rec:
    """Resolve an entity and check the caller's tool groups allow `op` on it. Returns its entityDefs."""
    info, defs = await resolve(s, name)
    target_info = (await resolve(s, target))[0] if target else None
    types = tuple(field_type(defs, k) for k in data) if data else ()
    req = Request(op, info, target_info, types)
    for e in (info, target_info):
        if is_secret(e):
            raise AtroError("TOOL_NOT_ALLOWED", f"{e.name} holds sessions or credentials and is not available here.")
    if not s.policy.allows(req):
        groups = s.policy.groups_allowing(req)
        what = f"{op} {name} -> {target}" if target else f"{op} on {name}"
        hint = f" Tool groups that allow it: {', '.join(groups)}." if groups else ""
        raise AtroError("TOOL_NOT_ALLOWED", f"{what} is not enabled.{hint}")
    return defs


async def relation_target(s: Session, name: str, rel: str) -> str:
    _, defs = await resolve(s, name)
    target = ((defs.get("links") or {}).get(rel) or {}).get("entity")
    if not isinstance(target, str):
        raise AtroError("NOT_FOUND", f'{name} has no relation "{rel}"')
    return target


# ---- formatting ---------------------------------------------------------------


def text_fields(defs: Rec) -> list[str]:
    fields = defs.get("fields") or {}
    wanted = (defs.get("collection") or {}).get("textFilterFields") or ["name"]
    usable = [f for f in wanted if str((fields.get(f) or {}).get("type")) in TEXT_TYPES]
    return usable or (["name"] if "name" in fields else [])


def default_select(defs: Rec) -> list[str]:
    fields = defs.get("fields") or {}
    keys = dict.fromkeys(["id", "name", *text_fields(defs), "modifiedAt"])
    return [f for f in keys if f == "id" or f in fields]


def pick(rec: Rec, keys: list[str]) -> Rec:
    return {k: rec[k] for k in keys if k in rec}


def visible_fields(defs: Rec, rec: Rec) -> Rec:
    """Drop internal JSON blobs unless asked for; they duplicate typed fields."""
    fields = defs.get("fields") or {}
    return {k: v for k, v in rec.items() if str((fields.get(k) or {}).get("type")) not in HIDDEN_TYPES}


def with_link(s: Session, entity: str, rec: Rec) -> Rec:
    out = compact(rec) or {}
    if isinstance(rec.get("id"), str):
        out["deepLink"] = record_link(s.public_url, entity, rec["id"])
    return out


def lang_headers(language: str | None, extra: dict[str, str] | None = None) -> dict[str, str]:
    return {**({"language": language} if language else {}), **(extra or {})}


def path(entity: str, id: str | None = None, suffix: str = "") -> str:
    return f"/{entity}" + (f"/{quote(id, safe='')}" if id is not None else "") + suffix


def selection(select: list[str] | None, defs: Rec) -> list[str]:
    return list(dict.fromkeys(["id", *select])) if select else default_select(defs)


async def record_actions(s: Session, entity: str, id: str) -> list[Rec]:
    actions = await s.client.get("/dynamicActions", {"entityName": entity, "id": id, "type": "record"}) or []
    return [
        a for a in actions
        if a.get("action") == "dynamicAction"
        and (a.get("data") or {}).get("action_id")
        and str(a.get("type")) not in UI_ACTIONS
    ]


# ---- tools: catalog-read ----------------------------------------------------------


async def list_entities(s: Session):
    """List entity types the agent can read (Product, Category, Brand, File, ...)."""
    scopes = (await s.client.metadata()).get("scopes", {})
    out = []
    for name, scope in sorted(scopes.items()):
        if not scope.get("entity") or scope.get("disabled") or scope.get("type") == "Relation":
            continue
        if not (scope.get("object") or scope.get("tab")):
            continue
        info = EntityInfo(name, classify(name, scope), scope.get("hasAttribute") is True)
        if s.policy.allows(Request("read", info)):
            out.append(compact({"name": name, "type": scope.get("type"), "kind": info.cls,
                                "hasAttributes": info.has_attributes or None}))
    return out


async def describe_entity(s: Session, entity: Entity):
    """Return the fields of an entity (type, required, enum options, link target) and its relations.
    Call before filtering, creating or updating records of an unfamiliar entity."""
    defs = await guard(s, "read", entity)
    links = defs.get("links") or {}
    fields: Rec = {}
    for name, f in (defs.get("fields") or {}).items():
        type_ = str(f.get("type"))
        if name.startswith("_") or f.get("emHidden") or f.get("openApiDisabled") or type_ in HIDDEN_TYPES:
            continue
        if f.get("notStorable") and type_ != "linkMultiple":
            continue
        fields[name] = compact({
            "type": type_,
            "required": f.get("required") or None,
            "readOnly": f.get("readOnly") or None,
            "options": f.get("options"),
            "entity": (links.get(name) or {}).get("entity"),
            "multilang": f.get("isMultilang") or None,
            "measure": f.get("measureId"),
        })
    relations = {
        name: link["entity"] for name, link in links.items()
        if link.get("type") in ("hasMany", "manyMany", "hasChildren") and link.get("entity")
    }
    return {"entity": entity, "textSearchFields": text_fields(defs), "fields": fields, "relations": relations}


async def search_records(
    s: Session,
    entity: Entity,
    query: Annotated[str | None, Field(description="Keywords matched (contains) against the entity text-search fields")] = None,
    where: Where = None,
    select: Select = None,
    sortBy: SortBy = None,
    asc: Asc = None,
    limit: Limit = 20,
    offset: Offset = 0,
    language: Language = None,
):
    """Search records of one entity by keyword and/or filters. Returns a page of compact records with deepLinks.
    Use get_record for full details."""
    defs = await guard(s, "read", entity)
    conditions = list(where or [])
    if query:
        fields = text_fields(defs)
        if not fields:
            raise AtroError("INVALID_REQUEST", f"{entity} has no text-search fields; use where")
        conditions.append({"type": "or", "value": [
            {"type": "like", "attribute": f, "value": f"%{query}%"} for f in fields
        ]})
    keys = selection(select, defs)
    res = await s.client.get(
        path(entity),
        {
            "select": ",".join(keys),
            "where": conditions or None,
            "offset": offset,
            "maxSize": limit,
            "sortBy": sortBy,
            "asc": bool(asc) if sortBy else None,
        },
        lang_headers(language),
    )
    items = res.get("list") or []
    return {
        **page(int(res.get("total", 0)), len(items), offset),
        "listLink": list_link(s.public_url, entity),
        "items": [with_link(s, entity, pick(r, keys)) for r in items],
    }


async def global_search(s: Session, query: Annotated[str, Field(min_length=2, description="Search text (min 2 characters)")]):
    """Search across all entities with global search enabled. Returns up to 20 {entity, id, name} matches."""
    res = await s.client.get("/globalSearch", {"q": query})
    scopes = (await s.client.metadata()).get("scopes", {})
    out = []
    for r in res.get("list") or []:
        name = str(r.get("_scope"))
        info = EntityInfo(name, classify(name, scopes.get(name) or {}))
        if s.policy.allows(Request("read", info)):
            rest = {k: v for k, v in r.items() if k != "_scope"}
            out.append({"entity": name, **with_link(s, name, rest)})
    return out


async def get_record(
    s: Session,
    entity: Entity,
    id: Id,
    select: Select = None,
    withAttributes: Annotated[bool, Field(description="Inline attribute values (entities with attributes only)")] = False,
    language: Language = None,
):
    """Get one record with all fields. Set withAttributes to include attribute values as flat fields."""
    defs = await guard(s, "read", entity)
    extra = {"Flatten-Attributes": "true"} if withAttributes else None
    rec = await s.client.get(path(entity, id), None, lang_headers(language, extra))
    return with_link(s, entity, pick(rec, ["id", *select]) if select else visible_fields(defs, rec))


async def list_related_records(
    s: Session,
    entity: Entity,
    id: Id,
    relation: Relation,
    where: Where = None,
    select: Select = None,
    sortBy: SortBy = None,
    asc: Asc = None,
    limit: Limit = 20,
    offset: Offset = 0,
):
    """List records linked to a record through a relation, e.g. a Product's categories or files."""
    await guard(s, "read", entity)
    target = await relation_target(s, entity, relation)
    defs = await guard(s, "read", target)
    keys = selection(select, defs)
    res = await s.client.get("/entityRelation", {
        "entityName": entity,
        "id": id,
        "link": relation,
        "where": where,
        "offset": offset,
        "maxSize": limit,
        "sortBy": sortBy,
        "asc": bool(asc) if sortBy else None,
    })
    items = res.get("list") or []
    return {
        "entity": target,
        **page(int(res.get("total", 0)), len(items), offset),
        "items": [with_link(s, target, pick(r, keys)) for r in items],
    }


async def get_attribute_values(s: Session, entity: Entity, id: Id, language: Language = None):
    """Get the attribute values of a record (Product and other entities with attributes), with attribute names."""
    await guard(s, "read", entity)
    values = await s.client.get(path(entity, id, "/attributeValues"), None, lang_headers(language)) or []
    ids = list(dict.fromkeys(str(v.get("attributeId")) for v in values))
    names: dict[str, Rec] = {}
    if ids:
        attrs = await s.client.get("/Attribute", {
            "select": "id,name,code",
            "where": [{"type": "in", "attribute": "id", "value": ids}],
            "maxSize": len(ids),
        })
        names = {str(a["id"]): {"name": a.get("name"), "code": a.get("code")} for a in attrs.get("list") or []}
    out = []
    for v in values:
        flags = {k: v.pop(k, None) for k in ("required", "readOnly", "protected", "visible")}
        out.append(compact({
            **names.get(str(v.get("attributeId")), {}),
            **v,
            # Only report flags that deviate from the default.
            "required": flags["required"] or None,
            "readOnly": flags["readOnly"] or None,
            "protected": flags["protected"] or None,
            "hidden": True if flags["visible"] is False else None,
        }))
    return out


# ---- tools: editing ------------------------------------------------------------


async def update_record(s: Session, entity: Entity, id: Id, data: Annotated[Data, Field(description="Fields to change")]):
    """Update fields of a record; only the given fields change. Multilingual values use suffixed fields,
    e.g. nameDeDe. Use set_attribute_values for attributes."""
    await guard(s, "update", entity, data=data)
    rec = await s.client.request("PATCH", path(entity, id), body=data)
    if rec is None:
        return {"id": id, "notModified": True, "deepLink": record_link(s.public_url, entity, id)}
    return with_link(s, entity, rec)


async def set_attribute_values(
    s: Session,
    entity: Entity,
    id: Id,
    values: Annotated[list[dict[str, Any]], Field(
        min_length=1,
        description="Each item needs attributeId plus value (or valueId/valueIds for list attributes, "
        "valueUnitId for measures)",
    )],
):
    """Create or update attribute values of a record. Unlisted attributes are untouched."""
    if any(not isinstance(v.get("attributeId"), str) for v in values):
        raise AtroError("INVALID_REQUEST", "Every value needs an attributeId")
    await guard(s, "attributes", entity)
    await s.client.request("POST", path(entity, id, "/upsertAttributeValues"), body=values)
    return {"updated": len(values), "deepLink": record_link(s.public_url, entity, id)}


async def list_record_actions(s: Session, entity: Entity, id: Id):
    """List the actions available on a record in its current state, such as workflow transitions configured
    in AtroPIM. Run one with run_record_action."""
    await guard(s, "action", entity)
    return [
        {"actionId": a["data"]["action_id"], "label": a.get("label"), "type": a.get("type")}
        for a in await record_actions(s, entity, id)
    ]


async def run_record_action(
    s: Session, entity: Entity, id: Id, actionId: Annotated[str, Field(description="actionId from list_record_actions")]
):
    """Run an action from list_record_actions on a record. AtroPIM validates it; on failure the message names
    what is missing."""
    await guard(s, "action", entity)
    # Re-read so only actions valid for the record's current state can run.
    action = next((a for a in await record_actions(s, entity, id) if a["data"]["action_id"] == actionId), None)
    if action is None:
        raise AtroError("NOT_FOUND", f"Action {actionId} is not available on this record now")
    suffix = f"{action.get('type')}{'Async' if action.get('inBackground') else ''}"
    res = await s.client.request("POST", f"/Action/{quote(actionId, safe='')}/{suffix}", body={"entityId": id})
    if isinstance(res, dict) and res.get("success") is False:
        raise AtroError("INVALID_REQUEST", str(res.get("message") or "Action failed"))
    return compact({"action": action.get("label"), **(res if isinstance(res, dict) else {}),
                    "deepLink": record_link(s.public_url, entity, id)})


async def create_record(s: Session, entity: Entity, data: Annotated[Data, Field(description="Field values")]):
    """Create a record. data holds field values; links take <link>Id / <link>Ids, or an object such as
    {"brand":{"name":"Acme"}} to find-or-create the linked record."""
    await guard(s, "create", entity)
    return with_link(s, entity, await s.client.request("POST", path(entity), body=data))


async def link_records(s: Session, entity: Entity, id: Id, relation: Relation, ids: Ids):
    """Link records to a record through a relation, e.g. add categories or files to a Product."""
    await guard(s, "link", entity, target=await relation_target(s, entity, relation))
    await s.client.request("POST", "/entityRelation", body={"entityName": entity, "id": id, "link": relation, "ids": ids})
    return {"linked": len(ids)}


async def unlink_records(s: Session, entity: Entity, id: Id, relation: Relation, ids: Ids):
    """Remove links between a record and related records. The related records are not deleted."""
    await guard(s, "link", entity, target=await relation_target(s, entity, relation))
    await s.client.request("DELETE", "/entityRelation", query={
        "entityName": entity, "id": id, "link": relation, "ids": ",".join(ids),
    })
    return {"unlinked": len(ids)}


async def upload_file_from_url(
    s: Session,
    url: Annotated[str, Field(pattern=r"^https?://", description="http(s) URL AtroPIM downloads the file from")],
    name: Annotated[str, Field(min_length=1, description="File name including extension")],
    folderId: str | None = None,
):
    """Create a File by letting AtroPIM download it from a URL. Attach it to records with link_records."""
    await guard(s, "upload", "File")
    body = {"url": url, "name": name, **({"folderId": folderId} if folderId else {})}
    return with_link(s, "File", await s.client.request("POST", "/File", body=body))


async def share_file(s: Session, id: Id):
    """Create a public URL for a File. Anyone with the URL can download it."""
    await guard(s, "share", "File")
    return await s.client.request("POST", path("File", id, "/createSharedUrl"))


# ---- tools: bulk-data --------------------------------------------------------------


async def upsert_records(
    s: Session,
    items: Annotated[list[dict[str, Any]], Field(
        min_length=1, max_length=5000, description='Each item: {"entity": "Brand", "payload": {...fields}}'
    )],
    background: bool = False,
):
    """Create or update many records. Existing records are matched by id, then unique fields. Up to 100 items run
    immediately and return a status each (Created, Updated, NotModified, Failed); set background for up to 5000
    and track the returned jobId with get_job."""
    if any(not isinstance(i.get("entity"), str) or not isinstance(i.get("payload"), dict) for i in items):
        raise AtroError("INVALID_REQUEST", "Each item needs entity and payload")
    if not background and len(items) > 100:
        raise AtroError("INVALID_REQUEST", "Use background for more than 100 items")
    for name in dict.fromkeys(i["entity"] for i in items):
        await guard(s, "bulk", name)
    if background:
        return await s.client.request("POST", "/upsertAsync", body=items)
    res = await s.client.request("POST", "/upsert", body=items) or []
    out = []
    for item, r in zip(items, res):
        # Older AtroCore versions nest the record under `entity`; newer ones return `id` directly.
        nested = r.get("entity")
        rec_id = r.get("id") or (nested.get("id") if isinstance(nested, dict) else None)
        out.append(compact({
            "status": r.get("status"),
            "message": r.get("message"),
            "id": rec_id,
            "deepLink": record_link(s.public_url, item["entity"], str(rec_id)) if rec_id else None,
        }))
    return out


async def mass_update_records(
    s: Session,
    entity: Entity,
    values: Annotated[Data, Field(description="Field values to apply")],
    ids: Annotated[list[str] | None, Field(min_length=1, max_length=500)] = None,
    where: Where = None,
):
    """Set the same field values on many records, selected by ids (runs now) or by a where filter (runs in the
    background; track the jobId with get_job). Check the filter with search_records first."""
    if (ids is None) == (not where):
        raise AtroError("INVALID_REQUEST", "Pass exactly one of ids or where")
    await guard(s, "bulk", entity)
    if ids:
        return await s.client.request("PATCH", "/entityMassUpdate", body={"entityName": entity, "ids": ids, "values": values})
    return await s.client.request("PATCH", "/entityMassUpdateAsync", body={"entityName": entity, "where": where, "values": values})


async def get_job(s: Session, id: Id):
    """Get the status of a background job started by upsert_records or mass_update_records."""
    await guard(s, "job", "Job")
    job = await s.client.get(path("Job", id))
    return compact(pick(job, ["id", "name", "status", "message", "createdAt", "startedAt", "endedAt"]))


# ---- tools: admin ------------------------------------------------------------------


async def delete_record(s: Session, entity: Entity, id: Id):
    """Delete a record. It moves to the AtroPIM recycle bin and can be restored there."""
    await guard(s, "delete", entity)
    await s.client.request("DELETE", path(entity, id))
    return {"deleted": True, "entity": entity, "id": id}


@dataclass(frozen=True)
class Tool:
    fn: Callable[..., Awaitable[Any]]
    # Listed when the caller's tool groups offer this operation.
    op: Op
    title: str
    annotations: ToolAnnotations


TOOLS = [
    Tool(list_entities, "read", "List entities", READ),
    Tool(describe_entity, "read", "Describe entity", READ),
    Tool(search_records, "read", "Search records", READ),
    Tool(global_search, "read", "Global search", READ),
    Tool(get_record, "read", "Get record", READ),
    Tool(list_related_records, "read", "List related records", READ),
    Tool(get_attribute_values, "read", "Get attribute values", READ),
    Tool(update_record, "update", "Update record", OVERWRITE),
    Tool(set_attribute_values, "attributes", "Set attribute values", OVERWRITE),
    Tool(list_record_actions, "action", "List record actions", READ),
    Tool(run_record_action, "action", "Run record action",
         ToolAnnotations(read_only_hint=False, destructive_hint=True, idempotent_hint=False, open_world_hint=False)),
    Tool(create_record, "create", "Create record", WRITE),
    Tool(link_records, "link", "Link records", WRITE.model_copy(update={"idempotent_hint": True})),
    Tool(unlink_records, "link", "Unlink records", OVERWRITE),
    Tool(upload_file_from_url, "upload", "Upload file from URL", WRITE.model_copy(update={"open_world_hint": True})),
    Tool(share_file, "share", "Share file", WRITE),
    Tool(upsert_records, "bulk", "Upsert records", OVERWRITE),
    Tool(mass_update_records, "bulk", "Mass update records", OVERWRITE),
    Tool(get_job, "job", "Get job", READ),
    Tool(delete_record, "delete", "Delete record",
         ToolAnnotations(read_only_hint=False, destructive_hint=True, idempotent_hint=True, open_world_hint=False)),
]
TOOL_OPS = {t.fn.__name__: t.op for t in TOOLS}


def _text(value: Any, error: bool = False) -> CallToolResult:
    text = value if isinstance(value, str) else json.dumps(value, ensure_ascii=False, separators=(",", ":"))
    return CallToolResult(content=[TextContent(type="text", text=text)], is_error=error)


def _bind(tool: Tool, resolver: Resolver) -> Callable[..., Awaitable[CallToolResult]]:
    """The tool as the SDK sees it: the arguments only, the caller's Session injected."""
    sig = inspect.signature(tool.fn, eval_str=True)

    async def call(**kwargs: Any) -> CallToolResult:
        try:
            return _text(await tool.fn(await resolver(), **kwargs))
        except AtroError as e:
            return _text(str(e), error=True)

    call.__name__ = tool.fn.__name__
    call.__doc__ = tool.fn.__doc__
    call.__signature__ = sig.replace(parameters=list(sig.parameters.values())[1:], return_annotation=inspect.Signature.empty)  # type: ignore[attr-defined]
    return call


def register_tools(server: MCPServer, resolver: Resolver, offered: Policy) -> None:
    """Register the tools the deployment's tool groups offer. Each call still checks the caller's own groups."""
    for tool in TOOLS:
        if offered.offers(tool.op):
            server.add_tool(
                _bind(tool, resolver),
                title=tool.title,
                description=inspect.cleandoc(tool.fn.__doc__ or ""),
                annotations=tool.annotations.model_copy(update={"title": tool.title}),
                structured_output=False,
            )
