"""
Multi-Account Manager - Orchestrates multiple FF bot accounts.
Controls all bots from one place, with Telegram integration.
"""

import os
import sys
import json
import asyncio
import logging
import random
import time

from bot_worker import BotWorker

logging.basicConfig(
    level=logging.INFO,
    format='%(asctime)s [Manager] %(levelname)s: %(message)s'
)
logger = logging.getLogger('manager')


class MultiAccountManager:
    """Manages multiple BotWorker instances."""

    def __init__(self):
        self.bots = []
        self.bot_tasks = []
        self.accounts_dir = "BIGBULL-ERA/ACCOUNTS"
        self.tokens_dir = "BIGBULL-ERA/TOKENS-JWT"

    def load_accounts(self, region=None):
        """Load all accounts from BIGBULL-ERA/ACCOUNTS/."""
        accounts = []
        if not os.path.exists(self.accounts_dir):
            logger.error(f"Accounts directory not found: {self.accounts_dir}")
            return accounts

        for filename in os.listdir(self.accounts_dir):
            if not filename.endswith('.json'):
                continue
            filepath = os.path.join(self.accounts_dir, filename)
            try:
                with open(filepath, 'r') as f:
                    data = json.load(f)
                for acc in data:
                    acc_region = acc.get('region', 'ME')
                    if region and acc_region != region:
                        continue
                    accounts.append(acc)
            except Exception as e:
                logger.error(f"Error loading {filepath}: {e}")

        logger.info(f"Loaded {len(accounts)} accounts")
        return accounts

    async def login_all(self, region=None, max_concurrent=3, delay_between=5):
        """Login all accounts with rate limiting."""
        accounts = self.load_accounts(region)
        if not accounts:
            logger.error("No accounts to login")
            return []

        results = []
        for i, acc in enumerate(accounts):
            uid = acc['uid']
            password = acc['password']
            name = acc.get('name', f'Bot-{i}')
            acc_region = acc.get('region', 'ME')

            logger.info(f"[{i+1}/{len(accounts)}] Logging in {name} (UID: {uid})...")

            bot = BotWorker(uid=uid, password=password, region=acc_region, name=name)

            success = await bot.login()
            if success:
                self.bots.append(bot)
                results.append({"name": name, "uid": uid, "status": "online"})
                logger.info(f"{name} logged in successfully!")
            else:
                results.append({"name": name, "uid": uid, "status": bot.status})
                logger.error(f"{name} login failed: {bot.status}")

            if i < len(accounts) - 1:
                wait = random.uniform(delay_between * 0.8, delay_between * 1.2)
                logger.info(f"Waiting {wait:.1f}s before next login...")
                await asyncio.sleep(wait)

        logger.info(f"Login complete: {len(self.bots)}/{len(accounts)} online")
        return results

    async def login_single(self, uid, password, region="ME", name="M3SBIOS"):
        """Login a single account."""
        bot = BotWorker(uid=uid, password=password, region=region, name=name)
        if await bot.login():
            self.bots.append(bot)
            return bot
        return None

    # ─── Guild Operations ───────────────────────────────────────────

    async def guild_join_all(self, guild_id, delay=2):
        """All bots join a guild."""
        results = []
        for i, bot in enumerate(self.bots):
            ok, msg = await bot.guild_join(guild_id)
            results.append({"name": bot.name, "success": ok, "message": msg[:50] if msg else ""})
            if i < len(self.bots) - 1:
                await asyncio.sleep(delay)
        return results

    async def guild_leave_all(self, guild_id, delay=2):
        """All bots leave a guild."""
        results = []
        for i, bot in enumerate(self.bots):
            ok, msg = await bot.guild_leave(guild_id)
            results.append({"name": bot.name, "success": ok, "message": msg[:50] if msg else ""})
            if i < len(self.bots) - 1:
                await asyncio.sleep(delay)
        return results

    async def guild_join_all_api(self, guild_id, delay=2):
        """All accounts join guild using API (no TCP needed)."""
        import aiohttp
        accounts = self.load_accounts()
        results = []
        for i, acc in enumerate(accounts):
            uid = acc['uid']
            pw = acc['password']
            name = acc.get('name', f'Bot-{i}')
            url = f"https://danger-guild-management-web.vercel.app/join?guild_id={guild_id}&uid={uid}&password={pw}"
            try:
                async with aiohttp.ClientSession() as session:
                    async with session.get(url, timeout=aiohttp.ClientTimeout(total=15)) as resp:
                        if resp.status == 200:
                            result = await resp.text()
                            results.append({"name": name, "uid": uid, "success": True, "msg": result[:80]})
                            logger.info(f"{name} joined guild {guild_id}")
                        else:
                            results.append({"name": name, "uid": uid, "success": False, "msg": f"HTTP {resp.status}"})
            except Exception as e:
                results.append({"name": name, "uid": uid, "success": False, "msg": str(e)[:50]})

            if i < len(accounts) - 1:
                await asyncio.sleep(delay)

        success = sum(1 for r in results if r["success"])
        logger.info(f"Guild join: {success}/{len(results)} succeeded")
        return results

    # ─── Squad Operations ───────────────────────────────────────────

    async def form_squad(self, bots_group):
        """Form a squad from a group of bots (max 4).
        
        Args:
            bots_group: list of BotWorker instances (first is leader)
        Returns:
            (success, info_dict)
        """
        if len(bots_group) < 2:
            return False, "Need at least 2 bots"

        leader = bots_group[0]
        members = bots_group[1:4]

        for bot in members:
            bot.auto_accept_invites = True

        # Step 1: Leader creates squad
        logger.info(f"Leader {leader.name} creating squad...")
        await leader.create_squad()
        await asyncio.sleep(3)

        # Wait for squad code
        retries = 0
        while not leader.squad_code and retries < 15:
            await asyncio.sleep(1)
            retries += 1

        code = leader.squad_code
        if code:
            logger.info(f"Squad code: {code}")

        # Step 2: Leader sends invite to each member
        for bot in members:
            if bot.account_uid:
                logger.info(f"Leader inviting {bot.name} (UID: {bot.account_uid})...")
                await leader.send_invite(bot.account_uid, squad_size=4)
                await asyncio.sleep(2)

        # Step 3: Wait for auto-accept
        await asyncio.sleep(5)
        joined = [bot.name for bot in members if bot.in_squad]
        for name in joined:
            logger.info(f"{name} confirmed in squad")

        if not joined:
            # Fallback: try joining via team code
            if code:
                logger.info("Invite-based join failed, trying team code...")
                for bot in members:
                    if not bot.in_squad:
                        await bot.join_squad(code)
                        await asyncio.sleep(2)
                await asyncio.sleep(3)
                joined = [bot.name for bot in members if bot.in_squad]

        if not joined:
            return False, "No members could join the squad"

        return True, {
            "leader": leader.name,
            "code": code or "invite-based",
            "members": joined,
            "total": len(joined) + 1
        }

    def _split_into_squads(self, bots, squad_size=4):
        """Split bots into groups of squad_size for parallel squad formation."""
        return [bots[i:i + squad_size] for i in range(0, len(bots), squad_size)]

    async def form_all_squads(self):
        """Form squads from all connected bots (groups of 4).
        
        With 50 bots → 12 squads of 4 + 1 group of 2.
        """
        online_bots = [b for b in self.bots if b.connected]
        if len(online_bots) < 2:
            return False, "Need at least 2 connected bots"

        groups = self._split_into_squads(online_bots)
        logger.info(f"Forming {len(groups)} squads from {len(online_bots)} bots...")

        results = []
        for i, group in enumerate(groups):
            logger.info(f"--- Squad {i+1}/{len(groups)} ({len(group)} bots) ---")
            ok, info = await self.form_squad(group)
            results.append({"squad": i + 1, "success": ok, "info": info})
            if i < len(groups) - 1:
                await asyncio.sleep(2)

        formed = sum(1 for r in results if r["success"])
        logger.info(f"Squads formed: {formed}/{len(groups)}")
        return True, results

    async def _run_squad_match_cycle(self, group, cycle_num, wait_after_match=20):
        """Run one match cycle for a single squad group."""
        leader = group[0]
        squad_id = f"Squad({leader.name})"

        # Form squad
        ok, info = await self.form_squad(group)
        if not ok:
            logger.error(f"{squad_id} cycle {cycle_num}: Squad formation failed: {info}")
            return {"squad": squad_id, "cycle": cycle_num, "status": "squad_failed", "info": info}

        members = info.get("members", [])
        logger.info(f"{squad_id} cycle {cycle_num}: Squad ready ({len(members)+1} members)")
        await asyncio.sleep(2)

        # Leader starts match (spam FS for 18s)
        match_ok = await leader.start_match(spam_duration=18, spam_delay=0.2)
        logger.info(f"{squad_id} cycle {cycle_num}: Match start {'OK (0600)' if match_ok else 'NO 0600'}")

        # Wait for match to play out
        logger.info(f"{squad_id} cycle {cycle_num}: Waiting {wait_after_match}s for match...")
        waited = 0
        while waited < wait_after_match:
            await asyncio.sleep(1)
            waited += 1
            # If match ended early (0700), break
            if not leader.in_match and match_ok:
                logger.info(f"{squad_id} cycle {cycle_num}: Match ended early at {waited}s")
                break

        # Leave squad
        for bot in group:
            await bot.leave_squad()
            await asyncio.sleep(0.3)
        await asyncio.sleep(2)

        return {
            "squad": squad_id,
            "cycle": cycle_num,
            "status": "match_started" if match_ok else "no_0600",
            "members": len(members) + 1
        }

    async def start_match_cycle(self, cycles=1, wait_time=20):
        """Full match cycle: form squads → start matches → wait → leave → repeat.
        
        All squads run in PARALLEL for maximum throughput.
        """
        online_bots = [b for b in self.bots if b.connected]
        if len(online_bots) < 2:
            return "Need at least 2 connected bots"

        groups = self._split_into_squads(online_bots)
        all_results = []

        for cycle in range(cycles):
            logger.info(f"\n{'='*60}")
            logger.info(f"=== MATCH CYCLE {cycle+1}/{cycles} — {len(groups)} squads ===")
            logger.info(f"{'='*60}")

            # Run all squad match cycles in parallel
            tasks = [
                self._run_squad_match_cycle(group, cycle + 1, wait_time)
                for group in groups
            ]
            cycle_results = await asyncio.gather(*tasks, return_exceptions=True)

            for result in cycle_results:
                if isinstance(result, Exception):
                    logger.error(f"Squad cycle error: {result}")
                    all_results.append({"cycle": cycle + 1, "status": "error", "error": str(result)})
                else:
                    all_results.append(result)
                    logger.info(f"  {result['squad']}: {result['status']}")

            # Reconnect any disconnected bots
            disconnected = [b for b in self.bots if not b.connected]
            if disconnected:
                logger.info(f"Reconnecting {len(disconnected)} disconnected bots...")
                for bot in disconnected:
                    await bot.reconnect(max_retries=2)
                    await asyncio.sleep(1)

            if cycle < cycles - 1:
                cooldown = random.uniform(3, 8)
                logger.info(f"Cooldown {cooldown:.0f}s before next cycle...")
                await asyncio.sleep(cooldown)

        # Summary
        started = sum(1 for r in all_results if isinstance(r, dict) and r.get("status") == "match_started")
        total = len(all_results)
        logger.info(f"\n=== FINAL: {started}/{total} matches started across {cycles} cycles ===")
        return all_results

    async def auto_start_loop(self, wait_after_match=20, max_cycles=0):
        """Continuous match loop — like auto_start from reference implementations.
        
        Runs indefinitely (max_cycles=0) or for a fixed number of cycles.
        Pattern: form squads → start matches → wait → leave → repeat.
        """
        cycle = 0
        while max_cycles == 0 or cycle < max_cycles:
            cycle += 1
            logger.info(f"\n{'#'*60}")
            logger.info(f"### AUTO-START CYCLE {cycle} ###")
            logger.info(f"{'#'*60}")

            results = await self.start_match_cycle(cycles=1, wait_time=wait_after_match)
            if isinstance(results, str):
                logger.error(f"Auto-start stopped: {results}")
                break

            # Brief pause between cycles
            await asyncio.sleep(random.uniform(2, 5))

        logger.info(f"Auto-start loop ended after {cycle} cycles")

    # ─── Team Code Join (Reference-style) ────────────────────────

    async def join_team_code_all(self, team_code, delay=2):
        """All bots join a team/squad using team code.
        This is the method used by reference implementations (subhajit-maji).
        Use this when a real player creates a custom room and shares the code."""
        online_bots = [b for b in self.bots if b.connected]
        results = []
        for i, bot in enumerate(online_bots):
            ok = await bot.join_team_code(team_code)
            results.append({"name": bot.name, "success": ok})
            if i < len(online_bots) - 1:
                await asyncio.sleep(delay)
        joined = sum(1 for r in results if r["success"])
        logger.info(f"Team code join: {joined}/{len(results)} bots joined {team_code}")
        return results

    async def auto_join_start_loop(self, team_code, wait_after_match=20,
                                   spam_duration=10, spam_delay=0.2, max_cycles=0):
        """Auto start loop — join team, spam FS, wait, leave, repeat.
        
        This is the exact pattern from subhajit-maji's auto_start_loop:
        1. Join team by code
        2. Spam FS (type 9) to start match
        3. Wait for match duration
        4. Leave squad
        5. Repeat
        
        NOTE: The bot account must have completed the tutorial for FS to work.
        If using new guest accounts, this will NOT start matches (error 13).
        """
        cycle = 0
        online_bots = [b for b in self.bots if b.connected]
        if not online_bots:
            logger.error("No connected bots")
            return

        leader = online_bots[0]

        while max_cycles == 0 or cycle < max_cycles:
            cycle += 1
            logger.info(f"\n{'#'*60}")
            logger.info(f"### AUTO JOIN+START CYCLE {cycle} ###")
            logger.info(f"{'#'*60}")

            # Step 1: All bots join team code
            for bot in online_bots:
                if not bot.in_squad:
                    await bot.join_team_code(team_code)
                    await asyncio.sleep(1)
            await asyncio.sleep(3)

            # Step 2: Leader spams FS to start match
            match_ok = await leader.start_match(
                spam_duration=spam_duration, spam_delay=spam_delay
            )
            logger.info(f"Cycle {cycle}: Match {'STARTED (0600)' if match_ok else 'FAILED (no 0600)'}")

            # Step 3: Wait for match
            waited = 0
            while waited < wait_after_match:
                await asyncio.sleep(1)
                waited += 1
                if not leader.in_match and match_ok:
                    break

            # Step 4: Leave squad
            for bot in online_bots:
                await bot.leave_squad()
                await asyncio.sleep(0.3)
            await asyncio.sleep(2)

            # Reconnect if needed
            for bot in self.bots:
                if not bot.connected:
                    await bot.reconnect(max_retries=2)

        logger.info(f"Auto join+start loop ended after {cycle} cycles")

    # ─── Tutorial Completion ───────────────────────────────────────

    async def complete_tutorials(self, delay=2):
        """Run tutorial completion on all connected bots."""
        online_bots = [b for b in self.bots if b.connected]
        if not online_bots:
            logger.warning("No connected bots to complete tutorials")
            return []

        results = []
        for i, bot in enumerate(online_bots):
            if bot.tutorial_completed:
                results.append({"name": bot.name, "status": "already_done"})
                continue
            ok = await bot.complete_tutorial()
            results.append({
                "name": bot.name,
                "status": "completed" if ok else "failed"
            })
            if i < len(online_bots) - 1:
                await asyncio.sleep(delay)

        done = sum(1 for r in results if r["status"] in ("completed", "already_done"))
        logger.info(f"Tutorial completion: {done}/{len(results)} bots ready")
        return results

    # ─── Mass Likes ─────────────────────────────────────────────────

    async def mass_likes(self, target_uid, delay=1):
        """All accounts send likes to a target UID."""
        import aiohttp
        accounts = self.load_accounts()
        like_urls = [
            f"https://likes-api-1.vercel.app/like?uid={target_uid}",
            f"https://likes-api-2.vercel.app/like?uid={target_uid}",
        ]
        success = 0
        for i, acc in enumerate(accounts):
            try:
                url = like_urls[i % len(like_urls)]
                async with aiohttp.ClientSession() as session:
                    async with session.get(url, timeout=aiohttp.ClientTimeout(total=10)) as resp:
                        if resp.status == 200:
                            success += 1
            except:
                pass
            await asyncio.sleep(delay)
        return {"target": target_uid, "sent": len(accounts), "success": success}

    # ─── Custom Room Operations ────────────────────────────────────

    async def create_and_join_custom_room(self, room_name="BOT-ROOM", room_password="1234", max_players=50):
        """One bot creates a custom room, all others join it."""
        online_bots = [b for b in self.bots if b.connected]
        if not online_bots:
            return False, "No connected bots"

        leader = online_bots[0]
        await leader.create_custom_room(room_name, room_password, max_players)
        await asyncio.sleep(3)

        # Other bots join (need room_id from server response — logged in listener)
        logger.info(f"Custom room created by {leader.name}. Others need room_id to join.")
        return True, {"creator": leader.name, "room_name": room_name}

    async def join_all_custom_room(self, room_id, room_password="1234", delay=1):
        """All bots join an existing custom room."""
        results = []
        for i, bot in enumerate([b for b in self.bots if b.connected]):
            ok = await bot.join_custom_room(room_id, room_password)
            results.append({"name": bot.name, "success": ok})
            if i < len(self.bots) - 1:
                await asyncio.sleep(delay)

        joined = sum(1 for r in results if r["success"])
        logger.info(f"Custom room join: {joined}/{len(results)} bots")
        return results

    # ─── Status ─────────────────────────────────────────────────────

    def get_all_status(self):
        """Get status of all bots."""
        return [bot.get_status() for bot in self.bots]

    def get_online_count(self):
        return sum(1 for b in self.bots if b.connected)

    async def disconnect_all(self):
        """Disconnect all bots."""
        for task in self.bot_tasks:
            task.cancel()
        self.bot_tasks.clear()
        for bot in self.bots:
            await bot.disconnect()
        self.bots.clear()
        logger.info("All bots disconnected")

    # ─── Run Background Tasks ───────────────────────────────────────

    async def start_all_listeners(self):
        """Start keep-alive and listeners for all connected bots."""
        tasks = []
        for bot in self.bots:
            if bot.connected:
                tasks.append(asyncio.create_task(bot.keep_alive_loop()))
                tasks.append(asyncio.create_task(bot.online_listener()))
        if tasks:
            self.bot_tasks = tasks
            logger.info(f"Started {len(tasks)} background tasks for {len(self.bots)} bots")


# ─── CLI Mode ───────────────────────────────────────────────────────

async def cli_main():
    """Interactive CLI for testing."""
    manager = MultiAccountManager()

    print("=" * 60)
    print("  FF Multi-Account Manager — 50-Bot Squad System")
    print("=" * 60)
    print("\nCommands:")
    print("  login [region]       - Login all accounts")
    print("  tutorial             - Complete tutorial for all bots")
    print("  status               - Show all bot statuses")
    print("  squad                - Form all squads (groups of 4)")
    print("  match [cycles]       - Match cycles (all squads parallel)")
    print("  autostart [cycles]   - Auto-start loop (0=infinite)")
    print("  jointeam <code>      - All bots join team by code")
    print("  autojoin <code> [c]  - Auto join+start loop (join team, FS, wait, leave)")
    print("  createroom [name]    - Create custom room")
    print("  joinroom <id> [pw]   - All bots join custom room")
    print("  guildjoin <id>       - All bots join guild")
    print("  guildleave <id>      - All bots leave guild")
    print("  guildjoin_api <id>   - Join guild via API (no TCP)")
    print("  disconnect           - Disconnect all")
    print("  quit                 - Exit")
    print()

    while True:
        try:
            cmd = input("> ").strip().split()
            if not cmd:
                continue

            action = cmd[0].lower()

            if action == "login":
                region = cmd[1] if len(cmd) > 1 else None
                results = await manager.login_all(region=region)
                for r in results:
                    icon = "OK" if r["status"] == "online" else "FAIL"
                    print(f"  [{icon}] {r['name']} (UID: {r['uid']}) — {r['status']}")
                # Auto-start listeners
                await manager.start_all_listeners()

            elif action == "tutorial":
                results = await manager.complete_tutorials()
                for r in results:
                    icon = "OK" if r["status"] in ("completed", "already_done") else "FAIL"
                    print(f"  [{icon}] {r['name']}: {r['status']}")

            elif action == "status":
                statuses = manager.get_all_status()
                if not statuses:
                    print("  No bots loaded")
                online = sum(1 for s in statuses if s["connected"])
                print(f"  Total: {len(statuses)} | Online: {online}")
                for s in statuses:
                    icon = "ON" if s["connected"] else "OFF"
                    print(f"  [{icon}] {s['name']} | UID: {s['uid']} | {s['status']}")

            elif action == "squad":
                ok, results = await manager.form_all_squads()
                if ok:
                    for r in results:
                        info = r["info"]
                        if r["success"]:
                            print(f"  [OK] Squad {r['squad']}: {info['leader']} + {info['members']}")
                        else:
                            print(f"  [FAIL] Squad {r['squad']}: {info}")
                else:
                    print(f"  Failed: {results}")

            elif action == "match":
                cycles = int(cmd[1]) if len(cmd) > 1 else 1
                results = await manager.start_match_cycle(cycles=cycles)
                if isinstance(results, str):
                    print(f"  Error: {results}")
                else:
                    started = sum(1 for r in results if isinstance(r, dict) and r.get("status") == "match_started")
                    print(f"  {started}/{len(results)} matches started")

            elif action == "autostart":
                max_cycles = int(cmd[1]) if len(cmd) > 1 else 0
                print(f"  Starting auto-start loop ({'infinite' if max_cycles == 0 else max_cycles} cycles)...")
                await manager.auto_start_loop(max_cycles=max_cycles)

            elif action == "createroom":
                name = cmd[1] if len(cmd) > 1 else "BOT-ROOM"
                ok, info = await manager.create_and_join_custom_room(room_name=name)
                if ok:
                    print(f"  [OK] Room created by {info['creator']}: {info['room_name']}")
                else:
                    print(f"  [FAIL] {info}")

            elif action == "joinroom" and len(cmd) > 1:
                room_id = cmd[1]
                password = cmd[2] if len(cmd) > 2 else "1234"
                results = await manager.join_all_custom_room(room_id, password)
                joined = sum(1 for r in results if r["success"])
                print(f"  {joined}/{len(results)} bots joined room {room_id}")

            elif action == "jointeam" and len(cmd) > 1:
                results = await manager.join_team_code_all(cmd[1])
                joined = sum(1 for r in results if r["success"])
                print(f"  {joined}/{len(results)} bots joined team {cmd[1]}")

            elif action == "autojoin" and len(cmd) > 1:
                team_code = cmd[1]
                max_cycles = int(cmd[2]) if len(cmd) > 2 else 0
                label = 'infinite' if max_cycles == 0 else max_cycles
                print(f"  Starting auto join+start loop (team={team_code}, {label} cycles)...")
                await manager.auto_join_start_loop(team_code, max_cycles=max_cycles)

            elif action == "guildjoin" and len(cmd) > 1:
                results = await manager.guild_join_all(cmd[1])
                for r in results:
                    icon = "OK" if r["success"] else "FAIL"
                    print(f"  [{icon}] {r['name']}: {r['message']}")

            elif action == "guildjoin_api" and len(cmd) > 1:
                results = await manager.guild_join_all_api(cmd[1])
                for r in results:
                    icon = "OK" if r["success"] else "FAIL"
                    print(f"  [{icon}] {r['name']}: {r['msg']}")

            elif action == "guildleave" and len(cmd) > 1:
                results = await manager.guild_leave_all(cmd[1])
                for r in results:
                    icon = "OK" if r["success"] else "FAIL"
                    print(f"  [{icon}] {r['name']}: {r['message']}")

            elif action == "disconnect":
                await manager.disconnect_all()
                print("  All bots disconnected")

            elif action in ("quit", "exit"):
                await manager.disconnect_all()
                break

            else:
                print(f"  Unknown command: {action}")

        except KeyboardInterrupt:
            await manager.disconnect_all()
            break
        except Exception as e:
            print(f"  Error: {e}")
            import traceback
            traceback.print_exc()


if __name__ == "__main__":
    asyncio.run(cli_main())
