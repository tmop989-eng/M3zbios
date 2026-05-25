# FF-Bot: Protocol Research Report & Testing Results

## Real Server Testing Results

Tested against live Free Fire MENA servers with 12 guest accounts.

### What Works (Verified)

| Feature | Status | Details |
|---------|--------|---------|
| Guest Login (OAuth + MajorLogin) | **Works** | 12/12 accounts login successfully |
| TCP Connection (Online + Chat) | **Works** | AES-encrypted connections stable |
| Squad Creation (OpEnSq type 1) | **Works** | Server returns squad data (612 bytes) |
| Squad Config (cHSq type 17) | **Works** | Server acknowledges config (616 bytes) |
| Squad Invites (SEnd_InV type 2) | **Works** | Members receive invite packets |
| Auto-Accept Invites (redzed) | **Works** | 4/4 bots joined squad automatically |
| Squad Code Detection | **Works** | Code extracted from field 5.31 |
| Chat Authentication | **Works** | Bots auth to squad chat channel |
| Join by Team Code (type 4) | **Works** | Bots join via team code |
| Guild Join (API) | **Works** | Tested with guild 3098242761 |
| Keep-Alive (type 99) | **Works** | Connections stay alive |
| Tutorial Packets (35/39/44/269) | **Sent** | Server accepts but doesn't fix error 32 |

### What Doesn't Work

| Feature | Status | Error | Root Cause |
|---------|--------|-------|------------|
| Match Start (FS type 9) | **Fails** | Error 32 | Server-side account state check |
| Custom Room (type 3) | **Fails** | 0 bytes | Requires CR card item |

### Error Code Progression (Match Start)

Through systematic testing, discovered the error code progression:
```
Error 13 → Fixed by sending tutorial packets (types 35/39/44/269)
Error 58 → Fixed by adding cHSq (type 17) before FS
Error 32 → UNRESOLVED — server-side account state check
```

**Error 32 is a server-side check that cannot be bypassed via protocol packets.**
New guest accounts must complete one training match in the actual game client
before the server will accept match start (FS) requests.

All open-source FF bot implementations (showtime24bd, subhajit-maji, redzedbot)
use pre-prepared accounts — none implement tutorial completion programmatically.

### Tested Packet Combinations (50+ tests)

| Test | Result |
|------|--------|
| OpEnSq → FS | Error 58 |
| OpEnSq → cHSq → FS | Error 32 |
| OpEnSq → cHSq → type15 → FS | Error 32 |
| OpEnSq → cHSq → FS (18s spam) | Error 32 |
| OpEnSq → cHSq → type10 → FS | Error 32 |
| cHSq with char_id=1 → FS | Error 58 |
| cHSq with char_id=62 → FS | Error 32 |
| cHSq with slots=0 → FS | Error 58 |
| Solo FS (no squad) | Error 2 |
| FS with enriched fields | Error 32 |
| FS with mode=4/6/region/char | Error 32 |
| Tutorial combos + FS | Error 32 |
| Profile settings (type 37) + FS | Error 32 |
| Simulated match result + FS | Error 32 |
| Type 3 (custom room) | 0 bytes |
| Type 5/6/12/13/16 | 0 bytes |
| Type 14 | 616 bytes (echo of squad state) |

---

## Verified Protocol — Packet Types

| Type | Name | Description | Fields |
|------|------|-------------|--------|
| 1 | OpEnSq | Create/Open Squad | `{1:1, 2:{2:"\x01", 3:1, 4:1, 5:"en", ...}}` |
| 2 | SEnd_InV | Send Squad Invite | `{1:2, 2:{1:uid, 2:region, 4:slot}}` |
| 3 | CreateRoom | Create Custom Room | `{1:3, 2:{1:name, 2:pass, 3:max, ...}}` |
| 4 | JoinSquad | Join via Team Code | `{1:4, 2:{5:code, 6:6, 8:1, 9:{...}}}` |
| 7 | ExiT | Leave Squad | `{1:7, 2:{1:uid}}` |
| 9 | FS | Start Match | `{1:9, 2:{1:uid}}` |
| 17 | cHSq | Squad Config | `{1:17, 2:{1:uid, 2:1, 3:slot, 4:62, ...}}` |
| 21 | Emote_k | Send Emote | `{1:21, 2:{1:uid, 2:emote_id, ...}}` |
| 33 | RedZed_SendInv | Invite Ack | `{1:33, 2:{1:uid, 2:region, ...}}` |
| 35 | TutorialComplete | Profile Update | `{1:35, 2:{1:uid, 2:1, 3:1, 5:1}}` |
| 39 | TutorialStart | Training Start | `{1:39, 2:{1:1, 2:0, 3:1, ...}}` |
| 44 | GameProgress | Progress Save | `{1:44, 2:{1:uid, 2:{...}}}` |
| 61 | JoinRoom | Join Custom Room | `{1:61, 2:{1:room_id, ...}}` |
| 78 | SpamRoom | Room Chat Spam | `{1:78, 2:{1:room, 2:msg, ...}}` |
| 99 | KeepAlive | Heartbeat | `{1:99, 2:{1:timestamp}}` |
| 269 | DetailedStart | Device Info | `{1:269, 2:{1:8, 5:"samsung", ...}}` |

## Region Headers

| Region | Header |
|--------|--------|
| ME (Middle East) | `0515` |
| IND (India) | `0514` |
| BD (Bangladesh) | `0519` |

## Server Response Headers

| Header | Meaning |
|--------|---------|
| `0115` | Auth packet (client→server) |
| `0500` | Unencrypted protobuf data |
| `0514/0515/0519` | Encrypted game data (AES-CBC) |
| **`0600`** | **Match started** |
| `0700` | Match ended |

---

## Match Start Flow (Correct Sequence)

```
1. OpEnSq (type 1) — Create squad
2. cHSq (type 17) — Configure squad (REQUIRED)
   - Field 2.4 MUST be 62 (character ID)
   - Field 2.3 MUST be ≥1 (squad slots)
3. SEnd_InV (type 2) — Invite members
4. Wait for members to join
5. FS (type 9) spam for 18 seconds — Start match search
6. Wait for 0600 response — Match room data
```

**Note:** Step 5 (FS) only works with accounts that have completed
the in-game tutorial. New guest accounts get error 32.

---

## Architecture

```
MultiAccountManager
├── load_accounts()          → Load from BIGBULL-ERA/ACCOUNTS/*.json
├── login_all()              → Sequential login with rate limiting
├── complete_tutorials()     → Tutorial packets for all bots
├── start_all_listeners()    → Background tasks (keepalive + listener)
│
├── form_all_squads()        → 50 bots → groups of 4
├── form_squad(group)        → leader creates, members auto-join
│
├── start_match_cycle()      → All squads run parallel match cycles
├── auto_start_loop()        → Continuous cycling
│
├── join_team_code_all()     → All bots join via team code
├── auto_join_start_loop()   → Join + start + wait + leave loop
│
└── guild_join_all_api()     → Guild operations via API
```

---

## How To Use

```bash
cd ff-bot && python multi_account_manager.py

> login ME              # Login all ME accounts
> tutorial              # Send tutorial packets
> status                # Check bot statuses
> squad                 # Form squads (groups of 4)
> match 1               # Run 1 match cycle
> autostart 5           # Auto-start 5 cycles
> jointeam <code>       # All bots join team by code
> autojoin <code>       # Auto join+start loop
> guildjoin <id>        # Join guild
> disconnect            # Disconnect all
```

### For Match Start to Work

Accounts must complete one training match in-game first.
After tutorial completion, use `match` or `autostart` commands.
