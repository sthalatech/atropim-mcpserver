#!/usr/bin/env python3
"""Live smoke test against an AtroPIM with this module installed.

    ATROPIM_URL=http://localhost:8000 ATROPIM_AUTH='Admin:<atropim session token>' python3 tests/smoke.py

ATROPIM_AUTH is an AtroPIM admin session (user:token) used to create personal MCP tokens; everything the test
creates is deleted again. Optional: TEST_PRODUCT_ID for record-action checks.
"""
import base64, json, os, sys, urllib.error, urllib.request

URL = os.environ.get("ATROPIM_URL", "http://localhost:8000").rstrip("/")
ADMIN = {"Authorization-Token": base64.b64encode(os.environ["ATROPIM_AUTH"].encode()).decode()}
FAILED = []


def http(method, path, body=None, headers=None):
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(URL + path, data, method=method,
                                 headers={"Content-Type": "application/json", "Accept": "application/json", **(headers or {})})
    try:
        with urllib.request.urlopen(req) as r:
            text = r.read().decode()
            return r.status, (json.loads(text) if text else None), dict(r.headers)
    except urllib.error.HTTPError as e:
        text = e.read().decode()
        try:
            return e.code, json.loads(text) if text else None, dict(e.headers)
        except ValueError:
            return e.code, text, dict(e.headers)


def check(name, ok, detail=""):
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else f"  -> {detail}"))
    if not ok:
        FAILED.append(name)


def token(scopes, days=1):
    s, r, _ = http("POST", "/api/mcp/connections", {"name": "smoke " + ",".join(scopes), "scopes": scopes, "days": days}, ADMIN)
    assert s == 200, r
    return r["id"], r["token"]


class Client:
    def __init__(self, tok):
        self.h = {"Authorization": "Bearer " + tok, "Accept": "application/json, text/event-stream"}
        self.n = 0

    def rpc(self, method, params=None):
        self.n += 1
        return http("POST", "/api/mcp", {"jsonrpc": "2.0", "id": self.n, "method": method, "params": params or {}}, self.h)

    def call(self, tool, **args):
        s, r, _ = self.rpc("tools/call", {"name": tool, "arguments": args})
        assert s == 200 and "result" in r, (s, r)
        text = r["result"]["content"][0]["text"]
        if r["result"]["isError"]:
            return None, text
        return json.loads(text), None


created = []
try:
    # --- read-only connection
    rid, rtok = token(["catalog-read"])
    created.append(rid)
    ro = Client(rtok)
    s, r, _ = ro.rpc("initialize", {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "smoke", "version": "1"}})
    check("initialize", s == 200 and r["result"]["protocolVersion"] == "2025-06-18", r)
    s, r, _ = ro.rpc("tools/list")
    names = [t["name"] for t in r["result"]["tools"]]
    check("catalog-read lists only read tools", names == ["list_entities", "describe_entity", "search_records", "global_search",
                                                          "get_record", "list_related_records", "get_attribute_values"], names)
    ents, _ = ro.call("list_entities")
    en = {e["name"] for e in ents}
    check("list_entities has Product, hides secrets and system", "Product" in en and not en & {"AuthToken", "Connection", "User", "McpConnection"}, sorted(en)[:20])
    d, _ = ro.call("describe_entity", entity="Product")
    check("describe_entity", d and "name" in d["fields"] and "categories" in d["relations"], d and list(d)[:5])
    page, _ = ro.call("search_records", entity="Product", limit=2)
    check("search_records pages", page and page["count"] == 2 and page["has_more"] and page["items"][0]["deepLink"].endswith(page["items"][0]["id"]), page)
    pid = os.environ.get("TEST_PRODUCT_ID") or page["items"][0]["id"]
    rec, err = ro.call("get_record", entity="Product", id=pid)
    check("get_record", rec and rec["id"] == pid, err)
    rel, err = ro.call("list_related_records", entity="Product", id=pid, relation="categories")
    check("list_related_records", rel is not None and rel["entity"] == "Category", err)
    av, err = ro.call("get_attribute_values", entity="Product", id=pid)
    check("get_attribute_values", isinstance(av, list), err)
    gs, err = ro.call("global_search", query=rec["name"][:5])
    check("global_search", isinstance(gs, list), err)
    _, err = ro.call("update_record", entity="Product", id=pid, data={"name": "x"})
    check("unlisted tool refused", err and err.startswith("TOOL_NOT_ALLOWED"), err)
    _, err = ro.call("get_record", entity="AuthToken", id="x")
    check("secret entity refused", err and err.startswith("TOOL_NOT_ALLOWED") and "credentials" in err, err)
    _, err = ro.call("search_records", entity="Product", limit=0)
    check("argument validation", err and err.startswith("INVALID_REQUEST"), err)
    _, err = ro.call("get_record", entity="Product", id="does-not-exist")
    check("not found", err and err.startswith("NOT_FOUND"), err)

    # --- enrichment connection
    eid, etok = token(["product-enrichment"])
    created.append(eid)
    en_ = Client(etok)
    r, err = en_.call("update_record", entity="Product", id=pid, data={"name": rec["name"]})
    check("update_record without change -> notModified", r and r.get("notModified"), (r, err))
    _, err = en_.call("update_record", entity="Brand", id="x", data={"name": "y"})
    check("update outside scope names the scope", err and "catalog-management" in err, err)
    acts, err = en_.call("list_record_actions", entity="Product", id=pid)
    check("list_record_actions", isinstance(acts, list), err)

    # --- admin connection: write path on a throwaway Brand
    aid, atok = token(["admin"])
    created.append(aid)
    ad = Client(atok)
    b, err = ad.call("create_record", entity="Brand", data={"name": "MCP smoke brand"})
    check("create_record", b and b.get("id"), err)
    if b:
        u, err = ad.call("update_record", entity="Brand", id=b["id"], data={"description": "smoke"})
        check("update_record", u and u.get("description") == "smoke", (u, err))
        up, err = ad.call("upsert_records", items=[{"entity": "Brand", "payload": {"id": b["id"], "description": "smoke2"}}])
        check("upsert_records", up and up[0].get("status") in ("Updated", "NotModified"), (up, err))
        mu, err = ad.call("mass_update_records", entity="Brand", ids=[b["id"]], values={"description": "smoke3"})
        check("mass_update_records", err is None, err)
        dl, err = ad.call("delete_record", entity="Brand", id=b["id"])
        check("delete_record", dl and dl["deleted"], err)

    # --- revocation and bearer handling
    s, _, h = http("POST", "/api/mcp", {"jsonrpc": "2.0", "id": 1, "method": "ping"}, {"Authorization": "Bearer nope"})
    check("bad token -> 401 with resource_metadata", s == 401 and "resource_metadata=" in h.get("WWW-Authenticate", ""), (s, h))
    s, _, _ = http("DELETE", f"/api/mcp/connections/{rid}", None, ADMIN)
    s2, _, _ = ro.rpc("ping")
    check("revoked connection -> 401", s == 200 and s2 == 401, (s, s2))
    created.remove(rid)
finally:
    for cid in created:
        http("DELETE", f"/api/mcp/connections/{cid}", None, ADMIN)

print(f"\n{len(FAILED)} failed" if FAILED else "\nall passed")
sys.exit(1 if FAILED else 0)
