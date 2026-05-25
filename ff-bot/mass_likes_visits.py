"""
Mass Account Creator + Likes & Visits Sender for Free Fire
Creates guest accounts and sends likes/visits to a target UID.

Usage:
    python mass_likes_visits.py create 300       # Create 300 accounts
    python mass_likes_visits.py like <target_uid> # Send likes from all accounts
    python mass_likes_visits.py visit <target_uid> # Send visits from all accounts
    python mass_likes_visits.py all <target_uid>   # Send likes + visits
"""

import asyncio
import hashlib
import hmac
import json
import os
import random
import string
import sys
import time
from datetime import datetime
from urllib.parse import urlencode

import httpx
from Crypto.Cipher import AES
from Crypto.Util.Padding import pad

# ─── Constants ───────────────────────────────────────────────────────────────

AES_KEY = b'Yg&tc%DEuh6%Zc^8'
AES_IV = b'6oyZDr22E3ychjM%'
CLIENT_SECRET = "2ee44819e9b4598845141067b281621874d0d5d7af9d8f7e00c1e54715b7d1e3"
CLIENT_ID = "100067"
RELEASE_VERSION = "OB50"
USER_AGENT = "Dalvik/2.1.0 (Linux; U; Android 13; CPH2095 Build/RKQ1.211119.001)"

REGISTER_URL = "https://100067.connect.garena.com/api/v2/oauth/guest:register"
TOKEN_URLS = [
    "https://100067.connect.garena.com/oauth/guest/token/grant",
    "https://ffmconnect.live.gop.garenanow.com/oauth/guest/token/grant",
]
MAJOR_LOGIN_URL = "https://loginbp.ggblueshark.com/MajorLogin"
LIKE_URL = "https://clientbp.ggblueshark.com/LikeProfile"
VISIT_URL = "https://clientbp.ggblueshark.com/GetPlayerPersonalShow"

# ME region register URLs
REGISTER_URLS_ME = [
    "https://loginbp.common.ggbluefox.com/MajorRegister",
    "https://loginbp.ggblueshark.com/MajorRegister",
]

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
ACCOUNTS_DIR = os.path.join(CURRENT_DIR, "BIGBULL-ERA", "ACCOUNTS")
ACCOUNTS_FILE = os.path.join(ACCOUNTS_DIR, "mass-accounts.json")
USAGE_FILE = os.path.join(ACCOUNTS_DIR, "usage-tracking.json")

os.makedirs(ACCOUNTS_DIR, exist_ok=True)

REGION_LANG = {
    "ME": "ar", "IND": "hi", "ID": "id", "VN": "vi",
    "TH": "th", "BD": "bn", "PK": "ur", "TW": "zh",
    "CIS": "ru", "SAC": "es", "BR": "pt", "SG": "en",
}

# ─── Crypto helpers ──────────────────────────────────────────────────────────

def aes_encrypt(plaintext: bytes) -> bytes:
    cipher = AES.new(AES_KEY, AES.MODE_CBC, AES_IV)
    return cipher.encrypt(pad(plaintext, AES.block_size))


def aes_decrypt(ciphertext: bytes) -> bytes:
    cipher = AES.new(AES_KEY, AES.MODE_CBC, AES_IV)
    decrypted = cipher.decrypt(ciphertext)
    pad_len = decrypted[-1]
    return decrypted[:-pad_len]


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


def build_proto(fields: dict) -> bytes:
    result = bytearray()
    for k in sorted(fields.keys()):
        result.extend(encode_field(k, fields[k]))
    return bytes(result)


def create_like_protobuf(uid: int, region: str) -> bytes:
    msg = bytes([0x08]) + encode_varint(uid)
    region_bytes = region.encode('utf-8')
    msg += bytes([0x12]) + encode_varint(len(region_bytes)) + region_bytes
    return msg


def create_visit_protobuf(uid: int) -> bytes:
    msg = bytes([0x08]) + encode_varint(uid)
    msg += bytes([0x10]) + encode_varint(0)
    return msg


def generate_password() -> str:
    raw = str(random.randint(10**9, 10**10 - 1))
    return hashlib.sha256(raw.encode()).hexdigest().upper()


def random_ua() -> str:
    sdk_ver = random.randint(19, 45)
    model = random.choice([
        'SM-A325M', 'SM-G955N', 'SM-A515F', 'ASUS_Z01QD',
        'Redmi Note 9', 'CPH2095', 'RMX3085', 'POCO M3',
    ])
    android_ver = random.randint(10, 14)
    return f"GarenaMSDK/4.0.{sdk_ver}({model};Android {android_ver};en;HK;)"


# ─── Account persistence ────────────────────────────────────────────────────

def load_accounts() -> list:
    if os.path.exists(ACCOUNTS_FILE):
        with open(ACCOUNTS_FILE, 'r') as f:
            return json.load(f)
    return []


def save_accounts(accounts: list):
    with open(ACCOUNTS_FILE, 'w') as f:
        json.dump(accounts, f, indent=2, ensure_ascii=False)


def load_usage() -> dict:
    if os.path.exists(USAGE_FILE):
        with open(USAGE_FILE, 'r') as f:
            return json.load(f)
    return {}


def save_usage(usage: dict):
    with open(USAGE_FILE, 'w') as f:
        json.dump(usage, f, indent=2)


# ─── Account Creation ───────────────────────────────────────────────────────

async def create_guest_account(session: httpx.AsyncClient, region: str = "ME") -> dict | None:
    """Create a single guest account: register → token → MajorRegister."""
    password = generate_password()
    ua = random_ua()

    # Step 1: Guest Register
    payload = {"app_id": 100067, "client_type": 2, "password": password, "source": 2}
    headers = {
        "User-Agent": ua,
        "Accept": "application/json",
        "Content-Type": "application/json; charset=utf-8",
        "Accept-Encoding": "gzip",
        "Connection": "Keep-Alive",
    }

    for attempt in range(3):
        try:
            resp = await session.post(REGISTER_URL, json=payload, headers=headers, timeout=30)
            if resp.status_code == 429:
                wait = random.uniform(3, 8)
                print(f"  [REGISTER] Rate limited, waiting {wait:.0f}s...")
                await asyncio.sleep(wait)
                continue
            if resp.status_code == 403:
                await asyncio.sleep(random.uniform(2, 5))
                continue
            resp.raise_for_status()
            data = resp.json()
            if "data" not in data or "uid" not in data["data"]:
                print(f"  [REGISTER] No uid in response: {data}")
                return None
            uid = data["data"]["uid"]
            break
        except Exception as e:
            print(f"  [REGISTER] attempt {attempt+1} failed: {e}")
            await asyncio.sleep(1)
    else:
        return None

    await asyncio.sleep(random.uniform(0.1, 0.3))

    # Step 2: Token Grant
    token_payload = {
        "uid": str(uid),
        "password": password,
        "response_type": "token",
        "client_type": "2",
        "client_secret": CLIENT_SECRET,
        "client_id": CLIENT_ID,
    }
    token_headers = {
        "User-Agent": ua,
        "Accept-Encoding": "gzip",
        "Connection": "Keep-Alive",
        "Content-Type": "application/x-www-form-urlencoded",
    }

    access_token = None
    open_id = None
    for attempt in range(3):
        try:
            url = TOKEN_URLS[attempt % len(TOKEN_URLS)]
            resp = await session.post(url, data=token_payload, headers=token_headers, timeout=30)
            if resp.status_code == 429:
                await asyncio.sleep(random.uniform(3, 8))
                continue
            resp.raise_for_status()
            j = resp.json()
            access_token = j.get("access_token")
            open_id = j.get("open_id") or j.get("openId") or j.get("openid")
            if access_token and open_id:
                break
        except Exception as e:
            print(f"  [TOKEN] attempt {attempt+1} failed: {e}")
            await asyncio.sleep(1)

    if not access_token or not open_id:
        print(f"  [TOKEN] Failed for uid={uid}")
        return None

    await asyncio.sleep(random.uniform(0.1, 0.3))

    # Step 3: MajorRegister
    keystream = [0x30, 0x30, 0x30, 0x32, 0x30, 0x31, 0x37, 0x30,
                 0x30, 0x30, 0x30, 0x30, 0x32, 0x30, 0x31, 0x37,
                 0x30, 0x30, 0x30, 0x30, 0x30, 0x32, 0x30, 0x31,
                 0x37, 0x30, 0x30, 0x30, 0x30, 0x30, 0x32, 0x30]
    encoded_oid = ""
    for i in range(len(open_id)):
        encoded_oid += chr(ord(open_id[i]) ^ keystream[i % len(keystream)])

    try:
        import codecs
        field = codecs.decode(
            ''.join(c if 32 <= ord(c) <= 126 else f'\\u{ord(c):04x}' for c in encoded_oid),
            'unicode_escape'
        ).encode('latin1')
    except Exception:
        field = encoded_oid.encode('latin1', errors='replace')

    superscript = '⁰¹²³⁴⁵⁶⁷⁸⁹'
    rand_num = str(random.randint(1, 9999))
    name = f"0xMe{''.join(superscript[int(d)] for d in rand_num)}"
    lang_code = REGION_LANG.get(region.upper(), "en")

    proto_fields = {
        1: name,
        2: access_token,
        3: open_id,
        5: 102000007,
        6: 4,
        7: 1,
        13: 1,
        14: field,
        15: lang_code,
        16: 1,
        17: 1,
    }
    proto_bytes = build_proto(proto_fields)
    encrypted = aes_encrypt(proto_bytes)

    if region.upper() in ["ME", "TH"]:
        reg_url = REGISTER_URLS_ME[0]
        host = "loginbp.common.ggbluefox.com"
    else:
        reg_url = REGISTER_URLS_ME[1]
        host = "loginbp.ggblueshark.com"

    reg_headers = {
        "Accept-Encoding": "gzip",
        "Authorization": "Bearer",
        "Connection": "Keep-Alive",
        "Content-Type": "application/x-www-form-urlencoded",
        "Expect": "100-continue",
        "Host": host,
        "ReleaseVersion": RELEASE_VERSION,
        "User-Agent": USER_AGENT,
        "X-GA": "v1 1",
        "X-Unity-Version": "2018.4.",
    }

    for attempt in range(3):
        try:
            resp = await session.post(reg_url, data=encrypted, headers=reg_headers, timeout=30)
            if resp.status_code == 429:
                await asyncio.sleep(random.uniform(3, 8))
                continue
            break
        except Exception as e:
            print(f"  [REGISTER-MAJOR] attempt {attempt+1} failed: {e}")
            await asyncio.sleep(1)

    return {
        "uid": uid,
        "password": password,
        "region": region,
        "name": name,
        "date_created": datetime.now().strftime('%Y-%m-%d %H:%M:%S'),
    }


async def create_accounts_batch(count: int, region: str = "ME", concurrency: int = 5):
    """Create multiple accounts with controlled concurrency."""
    accounts = load_accounts()
    existing_count = len(accounts)
    print(f"\n{'='*60}")
    print(f" Mass Account Creator")
    print(f" Target: {count} accounts | Region: {region}")
    print(f" Existing: {existing_count} accounts")
    print(f"{'='*60}\n")

    semaphore = asyncio.Semaphore(concurrency)
    created = 0
    failed = 0

    async def create_one(idx: int):
        nonlocal created, failed
        async with semaphore:
            async with httpx.AsyncClient(verify=False) as session:
                result = await create_guest_account(session, region)
                if result:
                    accounts.append(result)
                    created += 1
                    if created % 10 == 0 or created == count:
                        save_accounts(accounts)
                    print(f"  [{created}/{count}] Created uid={result['uid']}")
                else:
                    failed += 1
                    print(f"  [FAIL] Account {idx+1} creation failed")
                await asyncio.sleep(random.uniform(0.2, 0.5))

    # Process in chunks to avoid overwhelming the API
    chunk_size = 20
    for chunk_start in range(0, count, chunk_size):
        chunk_end = min(chunk_start + chunk_size, count)
        tasks = [create_one(i) for i in range(chunk_start, chunk_end)]
        await asyncio.gather(*tasks)
        save_accounts(accounts)
        if chunk_end < count:
            wait = random.uniform(1, 3)
            print(f"  ... chunk done ({chunk_end}/{count}), waiting {wait:.1f}s ...")
            await asyncio.sleep(wait)

    save_accounts(accounts)
    print(f"\n{'='*60}")
    print(f" Done! Created: {created} | Failed: {failed}")
    print(f" Total accounts: {len(accounts)}")
    print(f" Saved to: {ACCOUNTS_FILE}")
    print(f"{'='*60}\n")
    return accounts


# ─── JWT / Auth ──────────────────────────────────────────────────────────────

def build_login_req_proto(open_id: str, access_token: str) -> bytes:
    """Build LoginReq protobuf manually (fields from kaifcodec's FreeFire.proto).
    Field 22: open_id, Field 23: open_id_type, Field 29: login_token, Field 99: orign_platform_type
    """
    msg = bytearray()
    # field 22 (open_id) - string
    msg.extend(encode_field(22, open_id))
    # field 23 (open_id_type) - string "4"
    msg.extend(encode_field(23, "4"))
    # field 29 (login_token) - string
    msg.extend(encode_field(29, access_token))
    # field 99 (orign_platform_type) - string "4"
    msg.extend(encode_field(99, "4"))
    return bytes(msg)


def parse_login_res_token(data: bytes) -> str | None:
    """Parse token (field 8, wire type 2) from LoginRes protobuf."""
    pos = 0
    while pos < len(data):
        if pos >= len(data):
            break
        # Read tag
        tag_byte = data[pos]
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

        if wire_type == 0:  # varint
            while pos < len(data) and data[pos] & 0x80:
                pos += 1
            pos += 1
        elif wire_type == 2:  # length-delimited
            length = 0
            shift = 0
            while pos < len(data):
                b = data[pos]
                length |= (b & 0x7F) << shift
                pos += 1
                shift += 7
                if not (b & 0x80):
                    break
            if field_num == 8:  # token field
                return data[pos:pos+length].decode('utf-8', errors='ignore')
            pos += length
        elif wire_type == 5:  # 32-bit
            pos += 4
        elif wire_type == 1:  # 64-bit
            pos += 8
        else:
            break
    return None


def build_full_major_login(open_id: str, access_token: str) -> bytes:
    """Build the full MajorLogin protobuf with device info (matches bot_worker.py)."""
    try:
        from Pb2 import MajoRLoGinrEq_pb2
        ml = MajoRLoGinrEq_pb2.MajorLogin()
        ml.event_time = time.strftime('%Y-%m-%d %H:%M:%S')
        ml.game_name = "free fire"
        ml.platform_id = 1
        ml.client_version = "1.123.1"
        ml.system_software = "Android OS 9 / API-28 (PQ3B.190801.10101846/G9650ZHU2ARC6)"
        ml.system_hardware = "Handheld"
        ml.telecom_operator = "Verizon"
        ml.network_type = "WIFI"
        ml.screen_width = 1920
        ml.screen_height = 1080
        ml.screen_dpi = "280"
        ml.processor_details = "ARM64 FP ASIMD AES VMH | 2865 | 4"
        ml.memory = 3003
        ml.gpu_renderer = "Adreno (TM) 640"
        ml.gpu_version = "OpenGL ES 3.1 v1.46"
        ml.unique_device_id = f"Google|{random.randint(10000000,99999999)}-{random.randint(1000,9999)}-{random.randint(1000,9999)}-{random.randint(1000,9999)}-{random.randint(100000000000,999999999999)}"
        ml.client_ip = f"{random.randint(100,223)}.{random.randint(1,254)}.{random.randint(1,254)}.{random.randint(1,254)}"
        ml.language = "en"
        ml.open_id = open_id
        ml.open_id_type = "4"
        ml.device_type = "Handheld"
        ml.access_token = access_token
        ml.platform_sdk_id = 1
        ml.network_operator_a = "Verizon"
        ml.network_type_a = "WIFI"
        ml.client_using_version = "7428b253defc164018c604a1ebbfebdf"
        ml.external_storage_total = 36235
        ml.external_storage_available = 31335
        ml.internal_storage_total = 2519
        ml.internal_storage_available = 703
        ml.game_disk_storage_available = 25010
        ml.game_disk_storage_total = 26628
        ml.external_sdcard_avail_storage = 32992
        ml.external_sdcard_total_storage = 36235
        ml.login_by = 3
        ml.library_path = "/data/app/com.dts.freefireth-1/lib/arm"
        ml.reg_avatar = 1
        ml.library_token = "5b892aaabd688e571f688053118a162b|/data/app/com.dts.freefireth-1/base.apk"
        ml.channel_type = 3
        ml.cpu_type = 2
        ml.cpu_architecture = "64"
        ml.client_version_code = "2019118695"
        ml.graphics_api = "OpenGLES2"
        ml.supported_astc_bitset = 16383
        ml.login_open_id_type = 4
        ml.loading_time = random.randint(10000, 15000)
        ml.release_channel = "android"
        ml.android_engine_init_flag = 110009
        ml.if_push = 1
        ml.is_vpn = 1
        ml.origin_platform_type = "4"
        ml.primary_platform_type = "4"
        return ml.SerializeToString()
    except ImportError:
        return build_login_req_proto(open_id, access_token)


# Region-specific MajorLogin URLs
MAJOR_LOGIN_URLS = {
    "ME": "https://loginbp.common.ggbluefox.com/MajorLogin",
    "IND": "https://loginbp.common.ggbluefox.com/MajorLogin",
    "BD": "https://loginbp.ggpolarbear.com/MajorLogin",
    "PK": "https://loginbp.ggpolarbear.com/MajorLogin",
    "BR": "https://loginbp.ggpolarbear.com/MajorLogin",
    "TH": "https://loginbp.ggpolarbear.com/MajorLogin",
    "VN": "https://loginbp.ggpolarbear.com/MajorLogin",
    "ID": "https://loginbp.ggpolarbear.com/MajorLogin",
}


def parse_login_res_field(data: bytes, target_field: int) -> str | None:
    """Parse a specific string field from LoginRes protobuf."""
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
                return data[pos:pos+length].decode('utf-8', errors='ignore')
            pos += length
        elif wire_type == 5:
            pos += 4
        elif wire_type == 1:
            pos += 8
        else:
            break
    return None


async def get_jwt(session: httpx.AsyncClient, uid: str, password: str, region: str = "ME") -> tuple[str | None, str | None]:
    """Get JWT token for a guest account."""
    # Step 1: OAuth token
    oauth_payload = {
        "uid": uid,
        "password": password,
        "response_type": "token",
        "client_type": "2",
        "client_secret": CLIENT_SECRET,
        "client_id": CLIENT_ID,
    }
    oauth_headers = {
        "User-Agent": USER_AGENT,
        "Connection": "Keep-Alive",
        "Accept-Encoding": "gzip",
        "Content-Type": "application/x-www-form-urlencoded",
    }

    access_token = None
    open_id = None
    for url in TOKEN_URLS:
        try:
            resp = await session.post(url, data=oauth_payload, headers=oauth_headers, timeout=15)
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

    # Step 2: MajorLogin with full protobuf
    login_bytes = build_full_major_login(open_id, access_token)
    encrypted = aes_encrypt(login_bytes)

    login_url = MAJOR_LOGIN_URLS.get(region.upper(), "https://loginbp.common.ggbluefox.com/MajorLogin")
    login_headers = {
        "User-Agent": "Dalvik/2.1.0 (Linux; U; Android 11; ASUS_Z01QD Build/PI)",
        "Connection": "Keep-Alive",
        "Accept-Encoding": "gzip",
        "Content-Type": "application/x-www-form-urlencoded",
        "Expect": "100-continue",
        "X-Unity-Version": "2018.4.11f1",
        "X-GA": "v1 1",
        "ReleaseVersion": "OB53",
    }

    # Try multiple endpoints
    urls_to_try = [login_url]
    if login_url != MAJOR_LOGIN_URL:
        urls_to_try.append(MAJOR_LOGIN_URL)

    for url in urls_to_try:
        try:
            resp = await session.post(url, data=encrypted, headers=login_headers, timeout=20)
            if resp.status_code != 200:
                continue

            # Parse token (field 8) and server_url (field 10)
            token = parse_login_res_token(resp.content)
            server_url = parse_login_res_field(resp.content, 10)
            if token:
                return token, server_url
        except Exception:
            continue

    return None, None


# ─── Like Sender ─────────────────────────────────────────────────────────────

CLIENT_FALLBACK_URLS = [
    "https://clientbp.ggpolarbear.com",
    "https://clientbp.common.ggbluefox.com",
    "https://client.ind.freefiremobile.com",
    "https://client.us.freefiremobile.com",
]


def _make_client_headers(jwt: str) -> dict:
    return {
        "User-Agent": USER_AGENT,
        "Connection": "Keep-Alive",
        "Accept-Encoding": "gzip",
        "Content-Type": "application/octet-stream",
        "Expect": "100-continue",
        "Authorization": f"Bearer {jwt}",
        "X-Unity-Version": "2018.4.11f1",
        "X-GA": "v1 1",
        "ReleaseVersion": "OB53",
    }


async def send_like(session: httpx.AsyncClient, jwt: str, target_uid: int, region: str = "ME", server_url: str = None) -> bool:
    """Send a like to target_uid using the given JWT."""
    like_payload = create_like_protobuf(target_uid, region)
    encrypted = aes_encrypt(like_payload)
    headers = _make_client_headers(jwt)

    urls_to_try = []
    if server_url:
        urls_to_try.append(server_url)
    urls_to_try.extend(u for u in CLIENT_FALLBACK_URLS if u not in urls_to_try)

    for base_url in urls_to_try:
        try:
            resp = await session.post(f"{base_url}/LikeProfile", data=encrypted, headers=headers, timeout=15)
            if resp.status_code == 200:
                return True
            if resp.status_code != 503:
                return False
        except Exception:
            continue
    return False


# ─── Visit Sender ────────────────────────────────────────────────────────────

async def send_visit(session: httpx.AsyncClient, jwt: str, target_uid: int, server_url: str = None) -> bool:
    """Send a profile visit to target_uid using the given JWT."""
    visit_payload = create_visit_protobuf(target_uid)
    encrypted = aes_encrypt(visit_payload)
    headers = _make_client_headers(jwt)

    urls_to_try = []
    if server_url:
        urls_to_try.append(server_url)
    urls_to_try.extend(u for u in CLIENT_FALLBACK_URLS if u not in urls_to_try)

    for base_url in urls_to_try:
        try:
            resp = await session.post(f"{base_url}/GetPlayerPersonalShow", data=encrypted, headers=headers, timeout=15)
            if resp.status_code == 200:
                return True
            if resp.status_code != 503:
                return False
        except Exception:
            continue
    return False


# ─── Mass Like/Visit Orchestrator ────────────────────────────────────────────

async def mass_action(target_uid: str, action: str = "all", concurrency: int = 20):
    """Send likes/visits from all accounts to target_uid."""
    accounts = load_accounts()
    # Also load existing MENA accounts
    mena_file = os.path.join(ACCOUNTS_DIR, "accounts-MENA.json")
    if os.path.exists(mena_file):
        with open(mena_file, 'r') as f:
            mena_accounts = json.load(f)
            for a in mena_accounts:
                if not any(str(x.get("uid")) == str(a.get("uid")) for x in accounts):
                    accounts.append({
                        "uid": a["uid"],
                        "password": a["password"],
                        "region": a.get("region", "ME"),
                    })

    if not accounts:
        print("No accounts found! Run 'create' first.")
        return

    target = int(target_uid)
    usage = load_usage()
    target_key = str(target)
    if target_key not in usage:
        usage[target_key] = {"liked": [], "visited": []}

    do_like = action in ("like", "all")
    do_visit = action in ("visit", "all")

    print(f"\n{'='*60}")
    print(f" Mass {'Like' if do_like else ''}{'/' if do_like and do_visit else ''}{'Visit' if do_visit else ''} Sender")
    print(f" Target UID: {target_uid}")
    print(f" Accounts: {len(accounts)}")
    print(f" Concurrency: {concurrency}")
    print(f"{'='*60}\n")

    semaphore = asyncio.Semaphore(concurrency)
    success_like = 0
    success_visit = 0
    fail = 0
    skip_like = 0
    skip_visit = 0

    async def process_account(acc: dict, idx: int):
        nonlocal success_like, success_visit, fail, skip_like, skip_visit
        uid = str(acc["uid"])
        pwd = acc["password"]

        already_liked = uid in usage[target_key].get("liked", [])
        already_visited = uid in usage[target_key].get("visited", [])

        need_like = do_like and not already_liked
        need_visit = do_visit and not already_visited

        if not need_like and not need_visit:
            if do_like and already_liked:
                skip_like += 1
            if do_visit and already_visited:
                skip_visit += 1
            return

        async with semaphore:
            async with httpx.AsyncClient(verify=False, timeout=20) as session:
                try:
                    region = acc.get("region", "ME")
                    jwt, server_url = await get_jwt(session, uid, pwd, region)
                    if not jwt:
                        print(f"  [{idx+1}] uid={uid} - JWT failed")
                        fail += 1
                        return

                    await asyncio.sleep(random.uniform(0.1, 0.3))

                    if need_like:
                        ok = await send_like(session, jwt, target, region, server_url)
                        if ok:
                            success_like += 1
                            usage[target_key].setdefault("liked", []).append(uid)
                            print(f"  [{idx+1}] uid={uid} - Like sent!")
                        else:
                            print(f"  [{idx+1}] uid={uid} - Like FAILED")
                            fail += 1

                    if need_visit:
                        await asyncio.sleep(random.uniform(0.05, 0.15))
                        ok = await send_visit(session, jwt, target, server_url)
                        if ok:
                            success_visit += 1
                            usage[target_key].setdefault("visited", []).append(uid)
                            print(f"  [{idx+1}] uid={uid} - Visit sent!")
                        else:
                            print(f"  [{idx+1}] uid={uid} - Visit FAILED")

                except Exception as e:
                    print(f"  [{idx+1}] uid={uid} - Error: {e}")
                    fail += 1

    # Process in chunks
    chunk_size = 50
    for chunk_start in range(0, len(accounts), chunk_size):
        chunk_end = min(chunk_start + chunk_size, len(accounts))
        tasks = [process_account(accounts[i], i) for i in range(chunk_start, chunk_end)]
        await asyncio.gather(*tasks)
        save_usage(usage)
        if chunk_end < len(accounts):
            print(f"  ... chunk {chunk_end}/{len(accounts)} done")
            await asyncio.sleep(random.uniform(0.5, 1.5))

    save_usage(usage)
    print(f"\n{'='*60}")
    print(f" Results for target {target_uid}:")
    if do_like:
        print(f"   Likes  - Sent: {success_like} | Skipped: {skip_like} | Failed: {fail}")
    if do_visit:
        print(f"   Visits - Sent: {success_visit} | Skipped: {skip_visit}")
    print(f" Total accounts processed: {len(accounts)}")
    print(f"{'='*60}\n")


# ─── Interactive Mode ────────────────────────────────────────────────────────

async def interactive():
    """Interactive command loop."""
    print(f"\n{'='*60}")
    print(f" Free Fire Mass Likes & Visits System")
    print(f"{'='*60}")
    print(f" Commands:")
    print(f"   create <count>      - Create guest accounts")
    print(f"   like <uid>          - Send likes from all accounts")
    print(f"   visit <uid>         - Send visits from all accounts")
    print(f"   all <uid>           - Send likes + visits")
    print(f"   status              - Show account counts")
    print(f"   exit                - Quit")
    print(f"{'='*60}\n")

    while True:
        try:
            cmd = input("> ").strip()
            if not cmd:
                continue

            parts = cmd.split()
            action = parts[0].lower()

            if action == "exit":
                break
            elif action == "status":
                accounts = load_accounts()
                mena_file = os.path.join(ACCOUNTS_DIR, "accounts-MENA.json")
                mena_count = 0
                if os.path.exists(mena_file):
                    with open(mena_file, 'r') as f:
                        mena_count = len(json.load(f))
                print(f"  Mass accounts: {len(accounts)}")
                print(f"  MENA accounts: {mena_count}")
                print(f"  Total: {len(accounts) + mena_count}")
            elif action == "create":
                count = int(parts[1]) if len(parts) > 1 else 300
                region = parts[2].upper() if len(parts) > 2 else "ME"
                await create_accounts_batch(count, region)
            elif action in ("like", "visit", "all"):
                if len(parts) < 2:
                    print("  Usage: like/visit/all <target_uid>")
                    continue
                target = parts[1]
                concurrency = int(parts[2]) if len(parts) > 2 else 20
                await mass_action(target, action, concurrency)
            else:
                print(f"  Unknown command: {action}")

        except KeyboardInterrupt:
            print("\n  Interrupted.")
            break
        except Exception as e:
            print(f"  Error: {e}")


# ─── CLI Entry ───────────────────────────────────────────────────────────────

async def main():
    if len(sys.argv) < 2:
        await interactive()
        return

    action = sys.argv[1].lower()

    if action == "create":
        count = int(sys.argv[2]) if len(sys.argv) > 2 else 300
        region = sys.argv[3].upper() if len(sys.argv) > 3 else "ME"
        await create_accounts_batch(count, region)

    elif action in ("like", "visit", "all"):
        if len(sys.argv) < 3:
            print(f"Usage: {sys.argv[0]} {action} <target_uid>")
            sys.exit(1)
        target = sys.argv[2]
        concurrency = int(sys.argv[3]) if len(sys.argv) > 3 else 20
        await mass_action(target, action, concurrency)

    elif action == "status":
        accounts = load_accounts()
        print(f"Total accounts: {len(accounts)}")

    else:
        print(f"Unknown action: {action}")
        print(f"Usage: {sys.argv[0]} create|like|visit|all|status")


if __name__ == "__main__":
    asyncio.run(main())
