import json

import pytest
from mcp import Client

from atropim_mcp.config import load_config
from atropim_mcp.server import create_server

pytestmark = pytest.mark.anyio


def server_for(fake, groups="catalog-read"):
    config = load_config(
        {"ATROPIM_URL": "http://pim.test", "ATROPIM_PUBLIC_URL": "https://pim.example", "ATROPIM_TOKEN": "t",
         "ATROPIM_TOOL_GROUPS": groups},
        [],
    )
    return create_server(config, fake.client())


async def call(client, name, args=None):
    res = await client.call_tool(name, args or {})
    text = res.content[0].text
    return res.is_error, text


async def test_catalog_read_lists_only_read_tools(atropim):
    async with Client(server_for(atropim())) as c:
        names = {t.name for t in (await c.list_tools()).tools}
    assert "search_records" in names
    assert "update_record" not in names
    assert "delete_record" not in names


async def test_search_turns_query_into_or_like_over_text_fields_and_pages(atropim):
    fake = atropim({"GET /api/Product": {"total": 3, "list": [{"id": "p1", "name": "Pendant", "sku": "S1", "data": {"x": 1}}]}})
    async with Client(server_for(fake)) as c:
        err, text = await call(c, "search_records", {"entity": "Product", "query": "pend", "limit": 1})
    assert not err, text
    q = fake.requests[-1].url.params
    assert q["select"] == "id,name,sku"
    assert q["maxSize"] == "1"
    assert q["where[0][type]"] == "or"
    assert q["where[0][value][1][attribute]"] == "sku"
    assert q["where[0][value][1][value]"] == "%pend%"
    assert "where[0][value][2][attribute]" not in q, 'non-text field "type" is skipped'
    out = json.loads(text)
    assert out["items"] == [{"id": "p1", "name": "Pendant", "sku": "S1", "deepLink": "https://pim.example/#Product/view/p1"}]
    assert out["next_offset"] == 1 and out["has_more"] is True


async def test_describe_entity_hides_json_blobs_and_reports_relations(atropim):
    async with Client(server_for(atropim())) as c:
        out = json.loads((await call(c, "describe_entity", {"entity": "Product"}))[1])
    assert "data" not in out["fields"]
    assert out["fields"]["status"] == {"type": "enum", "options": ["draft", "ready"]}
    assert out["relations"] == {"categories": "Category"}
    assert out["textSearchFields"] == ["name", "sku"]


async def test_errors_come_back_as_tool_errors_with_a_code(atropim):
    async with Client(server_for(atropim())) as c:
        err, text = await call(c, "search_records", {"entity": "Widget"})
        assert err and text.startswith('NOT_FOUND: Unknown entity "Widget"')
        err, text = await call(c, "get_record", {"entity": "Product", "id": "nope"})
        assert err and text.startswith("NOT_FOUND:")


async def test_system_entities_are_hidden_from_catalog_read(atropim):
    async with Client(server_for(atropim())) as c:
        err, text = await call(c, "search_records", {"entity": "User"})
        assert err and text.startswith("TOOL_NOT_ALLOWED: read on User is not enabled. Tool groups that allow it: admin")
        names = [e["name"] for e in json.loads((await call(c, "list_entities"))[1])]
    assert names == ["Category", "Product"]


async def test_assets_may_set_file_fields_but_not_other_fields(atropim):
    fake = atropim({"PATCH /api/Product/p1": {"id": "p1", "mainImageId": "f1"}})
    async with Client(server_for(fake, "assets")) as c:
        err, text = await call(c, "update_record", {"entity": "Product", "id": "p1", "data": {"mainImageId": "f1"}})
        assert not err, text
        err, text = await call(c, "update_record", {"entity": "Product", "id": "p1", "data": {"name": "x"}})
    assert err
    assert text.startswith("TOOL_NOT_ALLOWED: update on Product")
    assert text.endswith("product-enrichment, catalog-management, admin.")
    assert sum(r.method == "PATCH" for r in fake.requests) == 1


async def test_run_record_action_only_runs_actions_offered_now(atropim):
    actions = [
        {"action": "dynamicAction", "label": "Shortlist", "type": "workflowTransition", "data": {"action_id": "a1"}},
        {"action": "dynamicAction", "label": "Preview", "type": "previewTemplate", "data": {"action_id": "a2"}},
        {"action": "bookmark", "label": "Bookmark"},
    ]
    fake = atropim({
        "GET /api/dynamicActions": actions,
        "POST /api/Action/a1/workflowTransition": {"success": True, "message": "Moved"},
    })
    async with Client(server_for(fake, "product-enrichment")) as c:
        listed = json.loads((await call(c, "list_record_actions", {"entity": "Product", "id": "p1"}))[1])
        assert listed == [{"actionId": "a1", "label": "Shortlist", "type": "workflowTransition"}]
        ran = json.loads((await call(c, "run_record_action", {"entity": "Product", "id": "p1", "actionId": "a1"}))[1])
        assert ran["message"] == "Moved"
        assert fake.body() == {"entityId": "p1"}
        err, text = await call(c, "run_record_action", {"entity": "Product", "id": "p1", "actionId": "a2"})
    assert err and text.startswith("NOT_FOUND")


async def test_upsert_reports_status_per_item(atropim):
    fake = atropim({"POST /api/upsert": [{"status": "Created", "stored": True, "entity": "Category", "id": "c1"}]})
    async with Client(server_for(fake, "bulk-data")) as c:
        out = json.loads((await call(c, "upsert_records", {"items": [{"entity": "Category", "payload": {"name": "A"}}]}))[1])
    assert out == [{"status": "Created", "id": "c1", "deepLink": "https://pim.example/#Category/view/c1"}]


async def test_credential_entities_are_refused_even_for_admin(atropim):
    async with Client(server_for(atropim(), "all")) as c:
        for entity in ("AuthToken", "Connection"):
            err, text = await call(c, "search_records", {"entity": entity})
            assert err and text == f"TOOL_NOT_ALLOWED: {entity} holds sessions or credentials and is not available here."
        names = [e["name"] for e in json.loads((await call(c, "list_entities"))[1])]
    assert "Connection" not in names and "AuthToken" not in names
