"""
Vercel Serverless Function: Check account status and server health.

GET /api/status
"""

import json
import asyncio
from http.server import BaseHTTPRequestHandler
from pathlib import Path

import httpx

ACCOUNTS_FILE = Path(__file__).parent.parent / "ff-bot" / "BIGBULL-ERA" / "ACCOUNTS" / "mass-accounts.json"

CLIENT_URLS = [
    "https://clientbp.ggpolarbear.com",
    "https://clientbp.common.ggbluefox.com",
]


def load_accounts():
    if ACCOUNTS_FILE.exists():
        with open(ACCOUNTS_FILE) as f:
            return json.load(f)
    return []


async def check_servers():
    results = {}
    async with httpx.AsyncClient(verify=False, timeout=5) as session:
        for url in CLIENT_URLS:
            try:
                resp = await session.get(f"{url}/", timeout=5)
                results[url] = resp.status_code
            except Exception as e:
                results[url] = str(e)
    return results


class handler(BaseHTTPRequestHandler):
    def do_GET(self):
        accounts = load_accounts()
        servers = asyncio.run(check_servers())

        result = {
            "accounts": len(accounts),
            "servers": servers,
            "ready": any(v == 200 or v == 404 for v in servers.values()),
        }

        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Access-Control-Allow-Origin", "*")
        self.end_headers()
        self.wfile.write(json.dumps(result).encode())
