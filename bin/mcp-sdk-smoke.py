"""Check the MCP endpoint using the official Python MCP client."""
import asyncio
import os
import httpx
from mcp import ClientSession
from mcp.client.streamable_http import streamable_http_client

async def main():
    url=os.getenv("FITNESS_TEST_URL","http://127.0.0.1:18086")+os.getenv("FITNESS_MCP_TEST_PATH","/api.php?resource=mcp")
    async with httpx.AsyncClient(headers={"Authorization":"Bearer "+os.environ["FITNESS_TEST_TOKEN"]},timeout=20) as client:
        async with streamable_http_client(url,http_client=client) as (read,write,_):
            async with ClientSession(read,write) as session:
                initialized=await session.initialize()
                assert initialized.serverInfo.name=="ns-fitness-content"
                tools=await session.list_tools()
                assert len(tools.tools)==6
                categories=await session.call_tool("list_categories",{})
                assert not categories.isError
                category=categories.structuredContent["categories"][0]["id"]
                fields={"category_id":category,"title":"Official SDK isolated fixture","body":"仅用于隔离数据库兼容性验收。","media_kind":"none"}
                created=await session.call_tool("create_draft",fields)
                assert not created.isError
                row=created.structuredContent["article"]
                readback=await session.call_tool("get_article",{"id":row["id"]})
                assert readback.structuredContent["article"]["title"]==fields["title"]
                pending=await session.call_tool("submit_for_review",{"id":row["id"],"version":row["version"]})
                assert pending.structuredContent["article"]["state"]=="pending"
    print("PASS: official MCP Python SDK initialization, discovery, reads, draft writes and review submission")
asyncio.run(main())
