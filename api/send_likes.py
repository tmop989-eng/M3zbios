"""
Vercel Serverless Function: Send likes & visits from all accounts to a target UID.

POST /api/send_likes
Body: {"uid": 123456789, "action": "like"} | {"uid": 123456789, "action": "visit"} | {"uid": 123456789, "action": "all"}

GET /api/send_likes?uid=123456789&action=like
"""

import json
import os
import time
import random
import asyncio
from http.server import BaseHTTPRequestHandler
from pathlib import Path

from Crypto.Cipher import AES
from Crypto.Util.Padding import pad

import httpx


# ─── Constants ────────────────────────────────────────────────────────────────

AES_KEY = b'Yg&tc%DEuh6%Zc^8'
AES_IV = b'6oyZDr22E3ychjM%'
CLIENT_SECRET = "2ee44819e9b4598845141067b281621874d0d5d7af9d8f7e00c1e54715b7d1e3"
CLIENT_ID = "100067"
USER_AGENT = "Dalvik/2.1.0 (Linux; U; Android 13; CPH2095 Build/RKQ1.211119.001)"

TOKEN_URLS = [
    "https://100067.connect.garena.com/oauth/guest/token/grant",
    "https://ffmconnect.live.gop.garenanow.com/oauth/guest/token/grant",
]

MAJOR_LOGIN_URLS = {
    "ME": "https://loginbp.common.ggbluefox.com/MajorLogin",
    "IND": "https://loginbp.common.ggbluefox.com/MajorLogin",
    "BD": "https://loginbp.ggpolarbear.com/MajorLogin",
}

CLIENT_FALLBACK_URLS = [
    "https://clientbp.ggpolarbear.com",
    "https://clientbp.common.ggbluefox.com",
    "https://client.ind.freefiremobile.com",
    "https://client.us.freefiremobile.com",
]

ACCOUNTS_FILE = Path(__file__).parent.parent / "ff-bot" / "BIGBULL-ERA" / "ACCOUNTS" / "mass-accounts.json"


# ─── Crypto ───────────────────────────────────────────────────────────────────

def aes_encrypt(plaintext: bytes) -> bytes:
    cipher = AES.new(AES_KEY, AES.MODE_CBC, AES_IV)
    return cipher.encrypt(pad(plaintext, AES.block_size))


# ─── Protobuf helpers ────────────────────────────────────────────────────────

def encode_varint(value: int) -> bytes:
    result = bytearray()
    while value > 0x7F:
        result.append((value & 0x7F) | 0x80)
        value >>= 7
    result.append(value & 0x7F)
    return bytes(result)


def encode_field(field_num: int, value) -> bytes:
    if isinstance(value, int):
        tag = encode_varint((field_num << 3) | 0)
        return tag + encode_varint(value)
    elif isinstance(value, str):
        data = value.encode('utf-8')
        tag = encode_varint((field_num << 3) | 2)
        return tag + encode_varint(len(data)) + data
    elif isinstance(value, bytes):
        tag = encode_varint((field_num << 3) | 2)
        return tag + encode_varint(len(value)) + value
    return b''


def build_login_req_proto(open_id: str, access_token: str) -> bytes:
    msg = bytearray()
    msg.extend(encode_field(22, open_id))
    msg.extend(encode_field(23, "4"))
    msg.extend(encode_field(29, access_token))
    msg.extend(encode_field(99, "4"))
    return bytes(msg)


def create_like_protobuf(uid: int, region: str) -> bytes:
    msg = bytes([0x08]) + encode_varint(uid)
    region_bytes = region.encode('utf-8')
    msg += bytes([0x12]) + encode_varint(len(region_bytes)) + region_bytes
    return msg


def create_visit_protobuf(uid: int) -> bytes:
    return bytes([0x08]) + encode_varint(uid)


def parse_proto_string_field(data: bytes, target_field: int) -> str | None:
    pos = 0
    while pos < len(data):
        field_num = 0
        shift = 0
        while True:
            if pos >= len(data):
                return None
            b = data[pos]
            field_num |= (b & 0x7F) << shift
            pos += 1
            shift += 7
            if not (b & 0x80):
                break
        wire_type = field_num & 0x07
        field_num >>= 3
        if wire_type == 0:
            while pos < len(data) and data[pos] & 0x80:
                pos += 1
            pos += 1
        elif wire_type == 2:
            length = 0
            shift = 0
            while pos < len(data):
                b = data[pos]
                length |= (b & 0x7F) << shift
                pos += 1
                shift += 7
                if not (b & 0x80):
                    break
            if field_num == target_field:
                return data[pos:pos + length].decode('utf-8', errors='ignore')
            pos += length
        elif wire_type == 5:
            pos += 4
        elif wire_type == 1:
            pos += 8
        else:
            break
    return None


# ─── API helpers ──────────────────────────────────────────────────────────────

def load_accounts() -> list[dict]:
    if ACCOUNTS_FILE.exists():
        with open(ACCOUNTS_FILE) as f:
            return json.load(f)
    return []


async def get_jwt(session: httpx.AsyncClient, uid: str, password: str, region: str = "ME"):
    oauth_payload = {
        "uid": uid, "password": password,
        "response_type": "token", "client_type": "2",
        "client_secret": CLIENT_SECRET, "client_id": CLIENT_ID,
    }
    headers = {
        "User-Agent": USER_AGENT, "Connection": "Keep-Alive",
        "Accept-Encoding": "gzip", "Content-Type": "application/x-www-form-urlencoded",
    }

    access_token = open_id = None
    for url in TOKEN_URLS:
        try:
            resp = await session.post(url, data=oauth_payload, headers=headers, timeout=15)
            if resp.status_code == 200:
                data = resp.json()
                access_token = data.get("access_token")
                open_id = data.get("open_id")
                if access_token and open_id:
                    break
        except Exception:
            continue

    if not access_token or not open_id:
        return None, None

    login_bytes = build_login_req_proto(open_id, access_token)
    encrypted = aes_encrypt(login_bytes)

    login_url = MAJOR_LOGIN_URLS.get(region.upper(), "https://loginbp.common.ggbluefox.com/MajorLogin")
    login_headers = {
        "User-Agent": "Dalvik/2.1.0 (Linux; U; Android 11; ASUS_Z01QD Build/PI)",
        "Connection": "Keep-Alive", "Accept-Encoding": "gzip",
        "Content-Type": "application/x-www-form-urlencoded",
        "Expect": "100-continue", "X-Unity-Version": "2018.4.11f1",
        "X-GA": "v1 1", "ReleaseVersion": "OB53",
    }

    try:
        resp = await session.post(login_url, data=encrypted, headers=login_headers, timeout=20)
        if resp.status_code != 200:
            return None, None
        token = parse_proto_string_field(resp.content, 8)
        server_url = parse_proto_string_field(resp.content, 10)
        return token, server_url
    except Exception:
        return None, None


def _client_headers(jwt: str) -> dict:
    return {
        "User-Agent": USER_AGENT, "Connection": "Keep-Alive",
        "Accept-Encoding": "gzip", "Content-Type": "application/octet-stream",
        "Expect": "100-continue", "Authorization": f"Bearer {jwt}",
        "X-Unity-Version": "2018.4.11f1", "X-GA": "v1 1", "ReleaseVersion": "OB53",
    }


async def send_like(session: httpx.AsyncClient, jwt: str, target_uid: int, region: str, server_url: str = None) -> bool:
    encrypted = aes_encrypt(create_like_protobuf(target_uid, region))
    headers = _client_headers(jwt)
    urls = ([server_url] if server_url else []) + CLIENT_FALLBACK_URLS
    for base in dict.fromkeys(urls):
        try:
            resp = await session.post(f"{base}/LikeProfile", data=encrypted, headers=headers, timeout=15)
            if resp.status_code == 200:
                return True
            if resp.status_code != 503:
                return False
        except Exception:
            continue
    return False


async def send_visit(session: httpx.AsyncClient, jwt: str, target_uid: int, server_url: str = None) -> bool:
    encrypted = aes_encrypt(create_visit_protobuf(target_uid))
    headers = _client_headers(jwt)
    urls = ([server_url] if server_url else []) + CLIENT_FALLBACK_URLS
    for base in dict.fromkeys(urls):
        try:
            resp = await session.post(f"{base}/GetPlayerPersonalShow", data=encrypted, headers=headers, timeout=15)
            if resp.status_code == 200:
                return True
            if resp.status_code != 503:
                return False
        except Exception:
            continue
    return False


async def process_account(session, acc, target_uid, action, results):
    uid = str(acc["uid"])
    pwd = acc["password"]
    region = acc.get("region", "ME")

    try:
        jwt, server_url = await get_jwt(session, uid, pwd, region)
        if not jwt:
            results["failed"] += 1
            return

        await asyncio.sleep(random.uniform(0.05, 0.2))

        if action in ("like", "all"):
            ok = await send_like(session, jwt, target_uid, region, server_url)
            if ok:
                results["likes"] += 1
            else:
                results["like_failed"] += 1

        if action in ("visit", "all"):
            await asyncio.sleep(random.uniform(0.05, 0.1))
            ok = await send_visit(session, jwt, target_uid, server_url)
            if ok:
                results["visits"] += 1
            else:
                results["visit_failed"] += 1

    except Exception:
        results["failed"] += 1


async def run_mass_action(target_uid: int, action: str, max_concurrent: int = 20, count: int = 0, offset: int = 0):
    accounts = load_accounts()
    if not accounts:
        return {"error": "No accounts found", "total": 0}

    if count > 0:
        accounts = accounts[offset:offset + count]

    results = {
        "likes": 0, "visits": 0, "failed": 0,
        "like_failed": 0, "visit_failed": 0,
        "total": len(accounts), "target_uid": target_uid, "action": action,
    }
    semaphore = asyncio.Semaphore(max_concurrent)

    async def bounded(acc):
        async with semaphore:
            async with httpx.AsyncClient(verify=False, timeout=30) as session:
                await process_account(session, acc, target_uid, action, results)

    tasks = [bounded(acc) for acc in accounts]
    await asyncio.gather(*tasks)
    return results


# ─── Vercel Handler ───────────────────────────────────────────────────────────

class handler(BaseHTTPRequestHandler):
    def do_GET(self):
        from urllib.parse import urlparse, parse_qs
        query = parse_qs(urlparse(self.path).query)
        uid = query.get("uid", [None])[0]
        action = query.get("action", ["all"])[0]
        count = int(query.get("count", [0])[0])
        offset = int(query.get("offset", [0])[0])

        if not uid:
            self.send_response(400)
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(json.dumps({"error": "uid parameter required"}).encode())
            return

        try:
            target_uid = int(uid)
        except ValueError:
            self.send_response(400)
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(json.dumps({"error": "uid must be a number"}).encode())
            return

        if action not in ("like", "visit", "all"):
            action = "all"

        results = asyncio.run(run_mass_action(target_uid, action, count=count, offset=offset))

        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Access-Control-Allow-Origin", "*")
        self.end_headers()
        self.wfile.write(json.dumps(results).encode())

    def do_POST(self):
        content_length = int(self.headers.get("Content-Length", 0))
        body = self.rfile.read(content_length)

        try:
            data = json.loads(body) if body else {}
        except json.JSONDecodeError:
            self.send_response(400)
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(json.dumps({"error": "Invalid JSON"}).encode())
            return

        uid = data.get("uid")
        action = data.get("action", "all")
        count = int(data.get("count", 0))
        offset = int(data.get("offset", 0))

        if not uid:
            self.send_response(400)
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(json.dumps({"error": "uid field required"}).encode())
            return

        try:
            target_uid = int(uid)
        except (ValueError, TypeError):
            self.send_response(400)
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(json.dumps({"error": "uid must be a number"}).encode())
            return

        if action not in ("like", "visit", "all"):
            action = "all"

        results = asyncio.run(run_mass_action(target_uid, action, count=count, offset=offset))

        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Access-Control-Allow-Origin", "*")
        self.end_headers()
        self.wfile.write(json.dumps(results).encode())

    def do_OPTIONS(self):
        self.send_response(200)
        self.send_header("Access-Control-Allow-Origin", "*")
        self.send_header("Access-Control-Allow-Methods", "GET, POST, OPTIONS")
        self.send_header("Access-Control-Allow-Headers", "Content-Type")
        self.end_headers()
