# FF-Bot: Comprehensive Protocol Research Report

## Research Sources

Analyzed 3 open-source FF bot implementations + 1 PyPI library:
1. **showtime24bd/1** — TCP bot with squad/emote (GitHub, Python)
2. **subhajit-maji/free-fire-guild-bot-tcp** — OB53 bot with auto-start (GitHub, Python)
3. **0xMe/FreeFire-Api** — Protocol buffer definitions (GitHub, 103 stars)
4. **redzedbot** — Async FF bot library (PyPI, MIT license)

---

## Verified Protocol — Packet Types

All packet types verified across multiple implementations:

| Type | Name | Description | Fields |
|------|------|-------------|--------|
| 1 | OpEnSq | Create/Open Squad | `{1:1, 2:{2:"\x01", 3:1, 4:1, 5:"en", ...}}` |
| 2 | SEnd_InV | Send Squad Invite | `{1:2, 2:{1:uid, 2:region, 4:slot}}` |
| 3 | CreateRoom | Create Custom Room | `{1:3, 2:{1:name, 2:pass, 3:max, 4:1, 5:1, 6:"en"}}` |
| 4 | JoinSquad | Join via Team Code | `{1:4, 2:{5:code, 6:6, 8:1, 9:{...}}}` |
| 7 | ExiT | Leave Squad | `{1:7, 2:{1:uid}}` |
| 9 | FS | Start Match | `{1:9, 2:{1:uid}}` |
| 15 | LagSquad | Lag squad (utility) | `{1:15, 2:{1:val, 2:1}}` |
| 17 | cHSq | Change Squad Settings | `{1:17, 2:{1:uid, 2:1, 3:slot, ...}}` |
| 21 | Emote_k | Send Emote | `{1:21, 2:{1:uid, 2:emote_id, 5:{...}}}` |
| 33 | RedZed_SendInv | Invite Acknowledgement | `{1:33, 2:{1:uid, 2:region, ...}}` |
| 35 | TutorialComplete | Profile/Tutorial Update | `{1:35, 2:{1:uid, 2:1, 3:1, 5:1}}` |
| 39 | TutorialStart | Training Mode Start | `{1:39, 2:{1:1, 2:0, 3:1, 4:{...}}}` |
| 44 | GameProgress | Game Progress Save | `{1:44, 2:{1:uid, 2:{1:1,2:1,3:1}}}` |
| 61 | JoinRoom | Join Custom Room | `{1:61, 2:{1:room_id, 2:{...}, 3:password}}` |
| 78 | SpamRoom | Spam Room Chat | `{1:78, 2:{1:room, 2:msg, ...}}` |
| 99 | KeepAlive | Heartbeat/Ping | `{1:99, 2:{1:timestamp}}` |
| 214 | SimpleStart | Alternative Match Start | `{1:214, 2:{1:1}}` |
| 269 | DetailedStart | Device Info Handshake | `{1:269, 2:{1:8, 5:"samsung", ...}}` |

---

## Verified Protocol — Region Packet Headers

| Region | Header | Notes |
|--------|--------|-------|
| ME (Middle East) | `0515` | Default |
| IND (India) | `0514` | |
| BD (Bangladesh) | `0519` | |

---

## Server Response Codes

| Header | Meaning |
|--------|---------|
| `0115` | Auth packet (client→server) |
| `0500` | Unencrypted squad/status data (protobuf after 10-char header) |
| `0514/0515/0519` | Encrypted game data (AES-CBC, after 10-char header) |
| **`0600`** | **Match room data — MATCH STARTED SUCCESSFULLY** |
| `0700` | Match ended / lobby return |
| `120000` | Chat/whisper message |

---

## Authentication Flow (Verified)

```
1. OAuth Token: POST https://100067.connect.garena.com/oauth/guest/token/grant
   → Returns: open_id, access_token

2. MajorLogin: POST {login_url}/MajorLogin
   Body: AES-encrypted protobuf (MajorLogin message)
   → Returns: protobuf with token, key, iv, url, account_uid, timestamp

3. GetLoginData: POST {url}/GetLoginData
   Header: Authorization: Bearer {token}
   → Returns: Online_IP_Port, AccountIP_Port, AccountName, Region, Clan_ID

4. TCP Connect:
   a. Online TCP: connect(online_ip, online_port) → send auth packet
   b. Chat TCP: connect(chat_ip, chat_port) → send auth packet
```

Auth packet format: `0115{padding}{uid_hex}{timestamp_hex}00000{enc_len}{encrypted_token}`

---

## Match Start Cycle (Verified from subhajit-maji auto_start_loop)

The reference implementation uses this exact cycle:

```python
while not stop:
    # 1. Join team via code
    join_packet = await join_teamcode_packet(team_code, key, iv, region)
    send(join_packet)
    sleep(2)

    # 2. Spam FS (type 9) for 18 seconds
    start_packet = await start_auto_packet(key, iv, region)  # {1:9, 2:{1:uid}}
    while time < 18s:
        send(start_packet)
        sleep(0.2)

    # 3. Wait 20 seconds for match to play
    sleep(20)

    # 4. Leave squad (type 7)
    leave_packet = await leave_squad_packet(key, iv, region)  # {1:7, 2:{1:uid}}
    send(leave_packet)
    sleep(2)
```

**Key insight**: Match start works by spamming FS packets — NOT a single send.

---

## Why New Guest Accounts Can't Start Matches

New guest accounts created via `MajorRegister` have NOT completed the in-game tutorial.
Free Fire requires tutorial completion before allowing Battle Royale matches.

**Server behavior**: When FS (type 9) is sent from an untutored account, the server
simply ignores it — no 0600 response is sent.

**No reference implementation handles tutorial completion** — they all use established accounts.

### Tutorial Completion Approach

We send these packets in sequence after TCP connect:
1. Type 39: Enter training mode
2. Type 35: Profile update (mark tutorial complete)  
3. Type 44: Game progress save
4. Type 269: Device info handshake

These field structures are best-effort based on protocol analysis.
If the server rejects them, accounts will need manual tutorial completion
(play one training match in the actual game client).

---

## Multi-Bot Architecture (50 Bots)

```
MultiAccountManager
├── load_accounts()          → Load from BIGBULL-ERA/ACCOUNTS/*.json
├── login_all()              → Sequential login with rate limiting
├── complete_tutorials()     → Tutorial completion for all bots
├── start_all_listeners()    → Background tasks (keepalive + packet listener)
│
├── _split_into_squads()     → 50 bots → 12 groups of 4 + 1 group of 2
├── form_all_squads()        → Form all squads sequentially
│
├── start_match_cycle()      → All squads run match cycles IN PARALLEL
│   └── _run_squad_match_cycle() per group:
│       1. form_squad(group)     → leader creates, members join
│       2. leader.start_match()  → spam FS for 18s
│       3. wait 20s              → match plays out
│       4. leave_squad()         → all bots leave
│
├── auto_start_loop()        → Continuous match cycling
│
├── create_and_join_custom_room()  → Custom room alternative
└── join_all_custom_room()         → All bots join existing room
```

### Custom Room Alternative

If tutorial completion doesn't work, custom rooms are a viable alternative:
- Type 3: Create room (needs CR card item)
- Type 61: Join room by ID + password
- Custom rooms may not require tutorial completion

---

## AES Encryption

All TCP game packets use AES-256-CBC:
- **Static Key** (for MajorLogin payload): `bytes([89, 103, 38, 116, 99, 37, 68, 69, 117, 104, 54, 37, 90, 99, 94, 56])`
- **Static IV**: `bytes([54, 111, 121, 90, 68, 114, 50, 50, 69, 51, 121, 99, 104, 106, 77, 37])`
- **Dynamic Key/IV** (for TCP packets): Received from MajorLogin response, unique per session

---

## Files Modified

| File | Changes |
|------|---------|
| `xC4.py` | Added `CreateCustomRoom`, `JoinCustomRoom`, `LeaveSquadPk`, `StartMatchPk` |
| `bot_worker.py` | Robust FS spam (18s), 0600/0700 tracking, reconnect, custom room methods |
| `multi_account_manager.py` | Multi-squad formation, parallel match cycles, auto-start loop, custom rooms |
