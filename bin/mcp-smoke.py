"""Verify MCP protocol, scoped editing, conflict handling and review separation."""
import json
import os
import urllib.request
import urllib.error

BASE = os.getenv("FITNESS_TEST_URL", "http://127.0.0.1:18086")
PATH = os.getenv("FITNESS_MCP_TEST_PATH", "/api.php?resource=mcp")
TOKEN = os.environ["FITNESS_TEST_TOKEN"]
counter = 0

def http(payload=None, token=TOKEN, status=200, method="POST", extra=None, raw=None):
    headers = {"Accept":"application/json, text/event-stream","Content-Type":"application/json",
               "MCP-Protocol-Version":"2025-11-25"}
    if token is not None:
        headers["Authorization"] = "Bearer " + token
    headers.update(extra or {})
    data = raw if raw is not None else (json.dumps(payload).encode() if payload is not None else None)
    request = urllib.request.Request(BASE+PATH, data=data, headers=headers, method=method)
    try:
        response = urllib.request.urlopen(request, timeout=15)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        body = response.read()
        assert response.status == status, (response.status,body[:200])
        return json.loads(body) if body else None

def rpc(method, params=None, **kwargs):
    global counter
    counter += 1
    return http({"jsonrpc":"2.0","id":counter,"method":method,"params":params or {}},**kwargs)

def call(name, arguments=None, error=False):
    result = rpc("tools/call",{"name":name,"arguments":arguments or {}})["result"]
    assert result["isError"] == error, result
    return result["structuredContent"]

rpc("initialize",token=None,status=401)
rpc("initialize",token="x"*48,status=401)
rpc("initialize",extra={"Origin":"https://untrusted.example"},status=403)
http(raw=b"{bad",status=400)
http({"jsonrpc":"2.0","method":"tools/call","params":{"name":"create_draft","arguments":{}}},status=400)
http(method="GET",status=405)
init=rpc("initialize",{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"ns-ci","version":"1"}})["result"]
assert init["protocolVersion"] == "2025-11-25"
assert init["capabilities"]["tools"]["listChanged"] is False
assert http({"jsonrpc":"2.0","method":"notifications/initialized"},status=202) is None
tools=rpc("tools/list")["result"]["tools"]
names={tool["name"] for tool in tools}
assert names == {"list_categories","list_articles","get_article","create_draft","update_draft","submit_for_review"}
assert not any("publish" in name or "delete" in name for name in names)
assert rpc("unknown")["error"]["code"] == -32601
assert rpc("tools/call",{"name":"get_article","arguments":[]})["error"]["code"] == -32602
category=call("list_categories")["categories"][0]["id"]
fields={"category_id":category,"title":"MCP isolated fixture","body":"fixture only","media_kind":"none"}
row=call("create_draft",fields)["article"]
ident=row["id"]
assert row["state"] == "draft" and row["version"] == 1
assert call("get_article",{"id":ident})["article"]["title"] == fields["title"]
listed=call("list_articles",{"query":fields["title"],"state":"draft","limit":5})["articles"]
assert ident in [r["id"] for r in listed]
assert call("list_articles",{"query":"no_such_title_986543"})["articles"] == []
assert call("list_articles",{"limit":51},error=True)["code"] == 422
assert call("get_article",{"id":True},error=True)["code"] == 422
assert call("create_draft",{**fields,"action":"publish"},error=True)["code"] == 422
assert call("publish_article",{"id":ident},error=True)["code"] == 404
updated=call("update_draft",{**fields,"id":ident,"version":1,"body":"updated fixture"})["article"]
assert updated["version"] == 2
assert call("update_draft",{**fields,"id":ident,"version":1},error=True)["code"] == 409
pending=call("submit_for_review",{"id":ident,"version":2})["article"]
assert pending["state"] == "pending" and pending["version"] == 3
assert fields["title"] not in urllib.request.urlopen(BASE+"/").read().decode()
print("PASS: MCP auth, origin, JSON-RPC lifecycle, tool discovery, draft creation/editing, conflict handling and review separation")
