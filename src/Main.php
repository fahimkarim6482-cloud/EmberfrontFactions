<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\entity\Location;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\permission\PermissionAttachment;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\Position;
use Ramsey\Uuid\Uuid;

final class Main extends PluginBase{
	private Database $database;
	private FactionService $factionService;
	private ScoreboardService $scoreboardService;
	/** @var array<string, PermissionAttachment> */
	private array $rankAttachments = [];
	/** @var array<string, int> */
	private array $combatUntil = [];
	/** @var array<string, string> */
	private array $lastAttacker = [];
	/** @var array<string, bool> */
	private array $frozen = [];
	/** @var array<string, bool> */
	private array $factionChat = [];
	private int $announcementIndex = 0;
	private int $lastAnnouncementAt = 0;
	private int $scoreboardRefreshCounter = 0;

	protected function onEnable() : void{
		$this->saveDefaultConfig();
		$this->database = new Database($this->getDataFolder() . "emberfront.sqlite3");
		$this->factionService = new FactionService($this, $this->database);
		$this->scoreboardService = new ScoreboardService($this);
		$this->getServer()->getPluginManager()->registerEvents(new ServerListener($this), $this);
		$this->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() : void{
			$now = time();
			foreach($this->combatUntil as $uuid => $until){
				if($until <= $now){ unset($this->combatUntil[$uuid], $this->lastAttacker[$uuid]); }
			}
			foreach($this->getServer()->getOnlinePlayers() as $player){
				$tagged = max(0, ($this->combatUntil[$player->getUniqueId()->toString()] ?? 0) - $now);
				if($tagged > 0){ $player->sendTip("§cCombat tagged: {$tagged}s §8| §fDo not log out!"); }
				if($this->scoreboardRefreshCounter % 5 === 0){ $this->scoreboardService->update($player); }
			}
			++$this->scoreboardRefreshCounter;
			$interval = max(0, (int) $this->getConfig()->getNested("announcements.interval-seconds", 300));
			if($interval > 0 && $now - $this->lastAnnouncementAt >= $interval){
				$lines = $this->getConfig()->getNested("announcements.lines", []);
				if(is_array($lines) && count($lines) > 0){
					$this->getServer()->broadcastMessage("§8[§6" . $this->getConfig()->get("server-name", "EMBERFRONT") . "§8] §e" . $lines[$this->announcementIndex++ % count($lines)]);
				}
				$this->lastAnnouncementAt = $now;
			}
		}), 20);
		$this->getLogger()->info("Factions SMP systems loaded.");
	}

	protected function onDisable() : void{
		if(isset($this->scoreboardService)){
			foreach($this->getServer()->getOnlinePlayers() as $player){ $this->scoreboardService->remove($player); }
		}
		if(isset($this->database)){ $this->database->close(); }
	}
	public function db() : Database{ return $this->database; }
	public function factions() : FactionService{ return $this->factionService; }
	public function scoreboard() : ScoreboardService{ return $this->scoreboardService; }
	public function uuidFromString(string $uuid) : \Ramsey\Uuid\UuidInterface{ return Uuid::fromString($uuid); }
	public function isFrozen(Player $player) : bool{ return $this->frozen[$player->getUniqueId()->toString()] ?? false; }
	public function isFactionChatEnabled(Player $player) : bool{ return $this->factionChat[$player->getUniqueId()->toString()] ?? false; }
	public function toggleFactionChat(Player $player) : string{
		$uuid = $player->getUniqueId()->toString();
		if($this->factionService->member($uuid) === null){
			unset($this->factionChat[$uuid]);
			return "Join a faction before using faction chat.";
		}
		$this->factionChat[$uuid] = !$this->isFactionChatEnabled($player);
		return $this->factionChat[$uuid] ? "Faction chat enabled. Your messages now go to faction members." : "Faction chat disabled. Your messages now go to public chat.";
	}
	public function sendFactionChat(Player $player, string $message) : void{
		$member = $this->factionService->member($player->getUniqueId()->toString());
		if($member === null){
			unset($this->factionChat[$player->getUniqueId()->toString()]);
			$player->sendMessage("§cYou left your faction, so faction chat was turned off.");
			return;
		}
		$line = "§8[§6F§8] " . $this->rankPrefix($player) . " §f" . $player->getName() . " §8» " . $this->rankColor($player) . $message;
		foreach($this->database->all("SELECT uuid FROM faction_members WHERE faction_id = ?", [$member["faction_id"]]) as $row){
			$recipient = $this->getServer()->getPlayerByUUID($this->uuidFromString($row["uuid"]));
			$recipient?->sendMessage($line);
		}
	}

	public function touchPlayer(Player $player) : void{
		$uuid = $player->getUniqueId()->toString();
		$start = (int) $this->getConfig()->getNested("economy.starting-coins", 250);
		$this->database->execute("INSERT OR IGNORE INTO players(uuid, name, coins, updated_at) VALUES(?, ?, ?, ?)", [$uuid, $player->getName(), $start, time()]);
		$this->database->execute("UPDATE players SET name = ?, updated_at = ? WHERE uuid = ?", [$player->getName(), time(), $uuid]);
		$today = date("Y-m-d");
		$row = $this->database->one("SELECT mission_date FROM players WHERE uuid = ?", [$uuid]);
		if(($row["mission_date"] ?? "") !== $today){ $this->database->execute("UPDATE players SET mission_date = ?, mission_kills = 0, mission_claimed = 0 WHERE uuid = ?", [$today, $uuid]); }
		$powerRow = $this->database->one("SELECT last_power_day FROM players WHERE uuid = ?", [$uuid]);
		if(($powerRow["last_power_day"] ?? "") !== $today){
			$regen = max(0, (int) $this->getConfig()->get("power-regeneration-per-day", 1));
			$this->database->execute("UPDATE players SET power = MIN(10, power + ?), last_power_day = ? WHERE uuid = ?", [$regen, $today, $uuid]);
		}
	}

	public function rankPrefix(Player $player) : string{
		$row = $this->database->one("SELECT rank FROM players WHERE uuid = ?", [$player->getUniqueId()->toString()]);
		$rank = strtolower((string) ($row["rank"] ?? "member"));
		return (string) $this->getConfig()->getNested("ranks." . $rank . ".prefix", "§7[Member]");
	}
	public function rankColor(Player $player) : string{
		$row = $this->database->one("SELECT rank FROM players WHERE uuid = ?", [$player->getUniqueId()->toString()]);
		$rank = strtolower((string) ($row["rank"] ?? "member"));
		return (string) $this->getConfig()->getNested("ranks." . $rank . ".color", "§f");
	}
	public function applyRank(Player $player) : void{
		$this->removeRank($player);
		$row = $this->database->one("SELECT rank FROM players WHERE uuid = ?", [$player->getUniqueId()->toString()]);
		$rank = strtolower((string) ($row["rank"] ?? "member"));
		$attachment = $player->addAttachment($this);
		foreach(["emberfront.command.daily", "emberfront.command.menu"] as $permission){ $attachment->setPermission($permission, true); }
		$rankPermissions = $this->getConfig()->getNested("ranks." . $rank . ".permissions", []);
		if(is_array($rankPermissions)){ foreach($rankPermissions as $permission){ $attachment->setPermission((string) $permission, true); } }
		$this->rankAttachments[$player->getUniqueId()->toString()] = $attachment;
	}
	public function removeRank(Player $player) : void{
		$uuid = $player->getUniqueId()->toString();
		if(isset($this->rankAttachments[$uuid])){ $player->removeAttachment($this->rankAttachments[$uuid]); unset($this->rankAttachments[$uuid]); }
	}
	public function audit(string $actor, string $action, string $details) : void{ $this->database->execute("INSERT INTO audit_log(actor, action, details, created_at) VALUES(?, ?, ?, ?)", [$actor, $action, $details, time()]); }
	public function isPvpAllowed(Player $player) : bool{
		if(!$this->getConfig()->getNested("pvp.enabled", true)){ return false; }
		$spawn = $this->getConfig()->get("spawn", null);
		if(!is_array($spawn) || ($spawn["world"] ?? "") !== $player->getWorld()->getFolderName()){ return true; }
		$radius = max(0, (int) $this->getConfig()->getNested("pvp.spawn-safe-radius", 0));
		$position = $player->getPosition();
		$dx = $position->x - (float) $spawn["x"];
		$dz = $position->z - (float) $spawn["z"];
		return ($dx * $dx) + ($dz * $dz) >= $radius * $radius;
	}
	public function canEditAt(Player $player, Position $position) : bool{
		$owner = $this->factionService->claimOwner($position->getWorld()->getFolderName(), $position->getFloorX(), $position->getFloorZ());
		if($owner === null){ return true; }
		$member = $this->factionService->member($player->getUniqueId()->toString());
		return $member !== null && (int) $member["faction_id"] === (int) $owner["id"];
	}
	public function tagCombat(Player $victim, Player $attacker) : void{
		$duration = max(1, (int) $this->getConfig()->getNested("pvp.combat-tag-seconds", 15));
		$this->combatUntil[$victim->getUniqueId()->toString()] = time() + $duration;
		$this->combatUntil[$attacker->getUniqueId()->toString()] = time() + $duration;
		$this->lastAttacker[$victim->getUniqueId()->toString()] = $attacker->getUniqueId()->toString();
	}
	public function isCombatTagged(Player $player) : bool{ return ($this->combatUntil[$player->getUniqueId()->toString()] ?? 0) > time(); }
	public function handleQuit(Player $player) : void{
		$uuid = $player->getUniqueId()->toString();
		if(($this->combatUntil[$uuid] ?? 0) > time()){
			$this->database->execute("UPDATE players SET deaths = deaths + 1, season_deaths = season_deaths + 1, streak = 0, power = MAX(0, power - ?) WHERE uuid = ?", [(int) $this->getConfig()->get("death-power-loss", 1), $uuid]);
			$killer = $this->lastAttacker[$uuid] ?? "";
			if($killer !== ""){ $this->rewardPlayerKill($killer, $uuid); }
			$this->getServer()->broadcastMessage("§c{$player->getName()} combat-logged and lost power.");
		}
		unset($this->combatUntil[$uuid], $this->lastAttacker[$uuid], $this->frozen[$uuid], $this->factionChat[$uuid]);
	}
	public function recordPlayerDeath(Player $victim) : void{
		$uuid = $victim->getUniqueId()->toString();
		$this->database->execute("UPDATE players SET deaths = deaths + 1, season_deaths = season_deaths + 1, streak = 0, power = MAX(0, power - ?) WHERE uuid = ?", [(int) $this->getConfig()->get("death-power-loss", 1), $uuid]);
		$killer = $this->lastAttacker[$uuid] ?? "";
		if($killer !== ""){ $this->rewardPlayerKill($killer, $uuid); }
		unset($this->combatUntil[$uuid], $this->lastAttacker[$uuid]);
	}
	private function rewardPlayerKill(string $killer, string $victim) : void{
		if($killer === $victim){ return; }
		$reward = $this->creditUuid($killer, (int) $this->getConfig()->getNested("economy.kill-reward", 20));
		$this->database->execute("UPDATE players SET kills = kills + 1, season_kills = season_kills + 1, streak = streak + 1, best_streak = MAX(best_streak, streak + 1), power = MIN(10, power + 1), mission_kills = mission_kills + 1 WHERE uuid = ?", [$killer]);
		$streak = (int) ($this->database->one("SELECT streak FROM players WHERE uuid = ?", [$killer])["streak"] ?? 0);
		$streakRewards = $this->getConfig()->getNested("pvp.killstreak-rewards", [5 => 50, 10 => 150, 25 => 500]);
		if(is_array($streakRewards) && isset($streakRewards[$streak])){
			$bonus = max(0, (int) $streakRewards[$streak]);
			if($bonus > 0){ $bonus = $this->creditUuid($killer, $bonus); }
			$killerPlayer = $this->getServer()->getPlayerByUUID($this->uuidFromString($killer));
			if($killerPlayer !== null){ $killerPlayer->sendMessage("§6Kill streak reward: §e{$streak} kills §7(+{$bonus} coins)"); }
			$this->getServer()->broadcastMessage("§6" . ($killerPlayer?->getName() ?? "A player") . " reached a {$streak} kill streak!");
		}
	}
	public function rewardMobKill(Player $player) : void{ $this->credit($player, (int) $this->getConfig()->getNested("economy.mob-reward", 2)); }
	public function rewardFarmingDrops(Player $player, array $drops) : void{
		$income = 0;
		foreach($drops as $item){ if(in_array($item->getTypeId(), [59, 141, 142, 244], true)){ $income += $item->getCount(); } }
		if($income > 0){ $this->credit($player, $income * (int) $this->getConfig()->getNested("economy.farm-coin-per-crop", 1)); }
	}
	public function credit(Player $player, int $amount) : int{ return $this->creditUuid($player->getUniqueId()->toString(), $amount); }
	private function creditUuid(string $uuid, int $amount) : int{
		$row = $this->database->one("SELECT rank FROM players WHERE uuid = ?", [$uuid]);
		$rank = strtolower((string) ($row["rank"] ?? "member"));
		$multiplier = (float) $this->getConfig()->getNested("ranks." . $rank . ".coin-multiplier", 1.0);
		$reward = (int) floor(max(0, $amount) * max(0.0, min(5.0, $multiplier)));
		$this->database->execute("UPDATE players SET coins = coins + ? WHERE uuid = ?", [$reward, $uuid]);
		return $reward;
	}
	public function crateKeys(Player $player) : int{ return (int) ($this->database->one("SELECT crate_keys FROM players WHERE uuid = ?", [$player->getUniqueId()->toString()])["crate_keys"] ?? 0); }
	private function coins(string $uuid) : int{ return (int) ($this->database->one("SELECT coins FROM players WHERE uuid = ?", [$uuid])["coins"] ?? 0); }

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		$name = strtolower($command->getName());
		if($name === "f"){
			if(!$sender instanceof Player){ $sender->sendMessage("Use this command in game."); return true; }
			$sub = strtolower($args[0] ?? "help"); $a = array_slice($args, 1);
			if($sub === "create" && !isset($a[0])){ $sender->sendForm(new FactionCreateForm()); return true; }
			if($sub === "invite" && !isset($a[0])){ $sender->sendForm(new FactionInviteForm($this, $sender)); return true; }
			$target = isset($a[0]) ? $this->getServer()->getPlayerExact($a[0]) : null;
			$message = match($sub){
				"create" => $this->factionService->create($sender, $a[0] ?? ""), "invite" => $target ? $this->factionService->invite($sender, $target) : "Player must be online.",
				"chat" => $this->toggleFactionChat($sender),
				"accept" => $this->factionService->accept($sender), "leave" => $this->factionService->leave($sender), "kick" => $target ? $this->factionService->kick($sender, $target) : "Player must be online.",
				"promote" => $target ? $this->factionService->promote($sender, $target) : "Player must be online.", "leader" => $target ? $this->factionService->promote($sender, $target, true) : "Player must be online.",
				"claim" => $this->factionService->claim($sender), "unclaim" => $this->factionService->unclaim($sender), "unclaimall" => $this->factionService->unclaim($sender, true),
				"map" => $this->factionService->map($sender),
				"sethome" => $this->factionService->setHome($sender), "home" => $this->factionService->teleportHome($sender), "disband" => $this->factionService->disband($sender),
				"ally", "enemy", "neutral" => $this->factionService->relation($sender, $a[0] ?? "", $sub),
				"top" => $this->factionTop(), "info" => $this->factionInfo($a[0] ?? "", $sender), "help" => "§6/f create|invite|accept|kick|leave|disband|promote|leader|claim|unclaim|unclaimall|sethome|home|map|chat|ally|enemy|neutral|info|top", default => "Unknown faction command. Use /f help."
			};
			$sender->sendMessage($message); return true;
		}
		if($name === "menu"){
			if(!$sender instanceof Player){ $sender->sendMessage("Use this command in game."); return true; }
			$sender->sendForm(new MenuForm($this));
			return true;
		}
		if($name === "spawn"){
			if(!$sender instanceof Player){ $sender->sendMessage("Use in game."); return true; }
			if($this->isCombatTagged($sender)){ $sender->sendMessage("§cYou cannot teleport while combat tagged."); return true; }
			$s = $this->getConfig()->get("spawn", null); if(!is_array($s)){ $sender->sendMessage("§cSpawn is not set. An admin can use /setspawn."); return true; }
			$world = $this->getServer()->getWorldManager()->getWorldByName((string) $s["world"]); if($world === null){ $sender->sendMessage("§cSpawn world is not loaded."); return true; }
			$sender->teleport(new Location((float)$s["x"], (float)$s["y"], (float)$s["z"], $world, (float)($s["yaw"] ?? 0), (float)($s["pitch"] ?? 0))); return true;
		}
		if($name === "setspawn" || $name === "setarena"){
			if(!$sender instanceof Player){ $sender->sendMessage("Use in game."); return true; }
			$p = $sender->getPosition(); $path = $name === "setspawn" ? "spawn" : "arena";
			$this->getConfig()->set($path, ["world"=>$sender->getWorld()->getFolderName(),"x"=>$p->x,"y"=>$p->y,"z"=>$p->z,"yaw"=>$sender->getLocation()->getYaw(),"pitch"=>$sender->getLocation()->getPitch()]); $this->getConfig()->save(); $sender->sendMessage("§a" . ucfirst($path) . " location saved."); return true;
		}
		if($name === "arena"){
			if(!$sender instanceof Player){ $sender->sendMessage("Use this command in game."); return true; }
			if(strtolower($args[0] ?? "") !== "join") { $sender->sendForm(new ArenaForm($this)); return true; }
			if($this->isCombatTagged($sender)){ $sender->sendMessage("§cYou cannot teleport while combat tagged."); return true; }
			$s = $this->getConfig()->get("arena", null); if(!is_array($s)){ $sender->sendMessage("§cArena isn't set. Ask staff to use /setarena."); return true; }
			$world = $this->getServer()->getWorldManager()->getWorldByName((string)$s["world"]); if($world === null){ $sender->sendMessage("§cArena world isn't loaded. Ask staff to check the arena setup."); return true; }
			$sender->teleport(new Position((float)$s["x"],(float)$s["y"],(float)$s["z"],$world)); $sender->sendMessage("§aTeleported to the PvP arena."); return true;
		}
		if($name === "balance" || $name === "bal"){
			if(!$sender instanceof Player){ $sender->sendMessage("Use in game."); return true; }
			$target = isset($args[0]) ? $this->getServer()->getPlayerExact($args[0]) : $sender; if($target === null){ $sender->sendMessage("Player must be online."); return true; }
			$sender->sendMessage("§6" . $target->getName() . " balance: §e" . $this->coins($target->getUniqueId()->toString()) . " coins"); return true;
		}
		if($name === "pay"){
			if(!$sender instanceof Player || !isset($args[0],$args[1]) || !ctype_digit($args[1])){ $sender->sendMessage("Usage: /pay <online player> <amount>"); return true; }
			$t = $this->getServer()->getPlayerExact($args[0]); $amount=(int)$args[1]; if($t===null || $t===$sender || $amount<1 || $this->coins($sender->getUniqueId()->toString())<$amount){ $sender->sendMessage("§cCheck the player, amount, and your balance."); return true; }
			$this->database->execute("UPDATE players SET coins=coins-? WHERE uuid=?",[$amount,$sender->getUniqueId()->toString()]); $this->database->execute("UPDATE players SET coins=coins+? WHERE uuid=?",[$amount,$t->getUniqueId()->toString()]); $sender->sendMessage("§aPaid {$amount} coins to {$t->getName()}."); $t->sendMessage("§aReceived {$amount} coins from {$sender->getName()}."); return true;
		}
		if($name === "daily"){
			if(!$sender instanceof Player){ return true; } $row=$this->database->one("SELECT last_daily FROM players WHERE uuid=?",[$sender->getUniqueId()->toString()]); $today=date("Y-m-d"); if(($row["last_daily"]??"")===$today){ $sender->sendMessage("§cYou already claimed today's reward."); return true; }
			$coins=(int)$this->getConfig()->getNested("daily.coins",100); $this->database->execute("UPDATE players SET last_daily=? WHERE uuid=?",[$today,$sender->getUniqueId()->toString()]); $paid=$this->credit($sender,$coins); $sender->sendMessage("§aDaily reward: +{$paid} coins!"); return true;
		}
		if($name === "stats"){
			if(!$sender instanceof Player){ return true; }
			if(!isset($args[0])){ $sender->sendForm(new PlayerProfileForm($this, $sender)); return true; }
			$target=$this->getServer()->getPlayerExact($args[0]); if($target===null){$sender->sendMessage("Player must be online.");return true;} $r=$this->database->one("SELECT * FROM players WHERE uuid=?",[$target->getUniqueId()->toString()]);
			$rankKey=strtolower((string)($r["rank"]??"member"));$multiplier=max(0.0,min(5.0,(float)$this->getConfig()->getNested("ranks.".$rankKey.".coin-multiplier",1.0)));
			$sender->sendMessage("§6Stats: §f{$target->getName()} §8• §f".strtoupper($rankKey)."\n§eKills: §f{$r['kills']} §eDeaths: §f{$r['deaths']} §eK/D: §f".number_format((int)$r["kills"]/max(1,(int)$r["deaths"]),2)."\n§eCoins: §f{$r['coins']} §ePower: §f{$r['power']} §eBest streak: §f{$r['best_streak']}\n§eCoin reward boost: §a×".number_format($multiplier,2)); return true;
		}
		if($name === "baltop"){
			$rows=$this->database->all("SELECT name,coins FROM players ORDER BY coins DESC LIMIT 10"); foreach($rows as $i=>$r){$sender->sendMessage("§6".($i+1).". §f{$r['name']} §8- §e{$r['coins']} coins");} return true;
		}
		if($name === "killtop"){
			$rows = $this->database->all("SELECT name, kills, deaths, best_streak FROM players ORDER BY kills DESC, deaths ASC, best_streak DESC LIMIT 10");
			if($rows === []){ $sender->sendMessage("§7No player stats are available yet."); return true; }
			$sender->sendMessage("§6§lTop PvP Players");
			foreach($rows as $i => $r){ $sender->sendMessage("§e" . ($i + 1) . ". §f{$r['name']} §8• §c{$r['kills']} kills §8• §7{$r['deaths']} deaths §8• §6best streak {$r['best_streak']}"); }
			return true;
		}
		if($name === "season"){
			$sub = strtolower($args[0] ?? "top");
			if($sub === "top"){
				$seasonName = (string) $this->getConfig()->getNested("season.name", "Season 1");
				$rows = $this->database->all("SELECT name, season_kills, season_deaths FROM players WHERE season_kills > 0 OR season_deaths > 0 ORDER BY season_kills DESC, season_deaths ASC LIMIT 10");
				$sender->sendMessage("§6§l{$seasonName} PvP Leaderboard");
				if($rows === []){ $sender->sendMessage("§7No season stats recorded yet."); return true; }
				foreach($rows as $i => $r){ $sender->sendMessage("§e" . ($i + 1) . ". §f{$r['name']} §8• §c{$r['season_kills']} kills §8• §7{$r['season_deaths']} deaths"); }
				return true;
			}
			if($sub === "reset"){
				if(!$sender->hasPermission("emberfront.admin.season")){ $sender->sendMessage("§cNo permission."); return true; }
				$newName = trim(implode(" ", array_slice($args, 1)));
				if(preg_match('/^[\p{L}\p{N} _.-]{1,32}$/u', $newName) !== 1){ $sender->sendMessage("Use a season name with up to 32 letters, numbers, spaces, dots, underscores, or hyphens."); return true; }
				$this->database->execute("UPDATE players SET season_kills = 0, season_deaths = 0");
				$this->getConfig()->setNested("season.name", $newName);
				$this->saveConfig();
				$this->audit($sender->getName(), "season.reset", $newName);
				$this->getServer()->broadcastMessage("§6A new season has started: §e{$newName}§6!");
				return true;
			}
			$sender->sendMessage("Usage: /season top §8| §f/season reset <new name>");
			return true;
		}
		if($name === "shop" || $name === "buy" || $name === "sell"){
			if($name === "shop") { if($sender instanceof Player){ $sender->sendForm(new ShopForm($this)); } else { $sender->sendMessage("Shop: /buy bread|gold_ingot|iron_ingot <count>"); } return true; }
			if(!isset($args[0])){ $sender->sendMessage("§6Shop: §f/buy bread|gold_ingot|iron_ingot <count> §8| §f/sell hand"); return true; }
			if(!$sender instanceof Player){return true;} $itemName=strtolower($args[0]); $count=max(1,min(64,(int)($args[1]??1))); $prices=$this->getConfig()->getNested("shop.items",[]); $price=(int)($prices[$itemName]??0); $itemMap=["bread"=>\pocketmine\item\VanillaItems::BREAD(),"gold_ingot"=>\pocketmine\item\VanillaItems::GOLD_INGOT(),"iron_ingot"=>\pocketmine\item\VanillaItems::IRON_INGOT()];
			if($name==="buy"){$item=$itemMap[$itemName]??null; if($item===null || $price<=0 || $this->coins($sender->getUniqueId()->toString())<$price*$count){$sender->sendMessage("§cItem unavailable or not enough coins.");return true;} $item->setCount($count); if(!$sender->getInventory()->canAddItem($item)){$sender->sendMessage("§cYour inventory is full.");return true;} $this->database->execute("UPDATE players SET coins=coins-? WHERE uuid=?",[$price*$count,$sender->getUniqueId()->toString()]);$sender->getInventory()->addItem($item);$sender->sendMessage("§aBought {$count} {$itemName}.");return true;}
			$item=$sender->getInventory()->getItemInHand();$sellable=[\pocketmine\item\VanillaItems::WHEAT()->getTypeId(),\pocketmine\item\VanillaItems::CARROT()->getTypeId(),\pocketmine\item\VanillaItems::POTATO()->getTypeId(),\pocketmine\item\VanillaItems::IRON_INGOT()->getTypeId(),\pocketmine\item\VanillaItems::GOLD_INGOT()->getTypeId()];if($item->isNull()||!in_array($item->getTypeId(),$sellable,true)){$sender->sendMessage("§cHold wheat, carrots, potatoes, iron, or gold to sell.");return true;}$shopKey=str_replace(" ","_",strtolower($item->getVanillaName()));$unitPrice=max(0,(int)($prices[$shopKey]??0));if($unitPrice<1){$sender->sendMessage("§cThat item has no sell price.");return true;}$amount=$item->getCount()*$unitPrice;$sender->getInventory()->setItemInHand(\pocketmine\item\VanillaItems::AIR());$this->credit($sender,$amount);$sender->sendMessage("§aSold hand item for {$amount} coins.");return true;
		}
		if($name === "mission"){
			if(!$sender instanceof Player){return true;} if(!isset($args[0])){ $sender->sendForm(new MissionForm($this, $sender)); return true; } $r=$this->database->one("SELECT mission_kills,mission_claimed FROM players WHERE uuid=?",[$sender->getUniqueId()->toString()]);$goal=(int)$this->getConfig()->getNested("mission.kills",5);if(strtolower($args[0])==="claim") {if((int)$r["mission_kills"]<$goal||(int)$r["mission_claimed"]===1){$sender->sendMessage("§cMission not complete or already claimed.");}else{$coins=(int)$this->getConfig()->getNested("mission.reward",250);$this->database->execute("UPDATE players SET mission_claimed=1 WHERE uuid=?",[$sender->getUniqueId()->toString()]);$paid=$this->credit($sender,$coins);$sender->sendMessage("§aMission reward: {$paid} coins!");}return true;} $sender->sendForm(new MissionForm($this, $sender)); return true;
		}
		if($name === "ah"){
			$sub=strtolower($args[0]??"list");
			if($sub === "sell" && !isset($args[1])){ if(!$sender instanceof Player){ $sender->sendMessage("Use this in game."); return true; } $sender->sendForm(new AuctionSellForm()); return true; }
			if($sub === "own"){ if(!$sender instanceof Player){ $sender->sendMessage("Use this in game."); return true; } $sender->sendForm(new AuctionListingsForm($this, $sender)); return true; }
			if($sub==="sell"){
				if(!$sender instanceof Player || !isset($args[1]) || !ctype_digit($args[1])){$sender->sendMessage("Usage: /ah sell <price>");return true;}
				$price=(int)$args[1];$item=$sender->getInventory()->getItemInHand();
				if($item->isNull()||$price<1||$price>100000000){$sender->sendMessage("§cHold an item and choose a price from 1 to 100,000,000.");return true;}
				$nbt=(new \\pocketmine\\nbt\\LittleEndianNbtSerializer())->write(new \\pocketmine\\nbt\\TreeRoot($item->nbtSerialize()));
				$this->database->execute("INSERT INTO auctions(seller_uuid,seller_name,item_nbt,item_name,item_count,price,created_at) VALUES(?,?,?,?,?,?,?)",[$sender->getUniqueId()->toString(),$sender->getName(),base64_encode($nbt),$item->getName(),$item->getCount(),$price,time()]);
				$sender->getInventory()->setItemInHand(\\pocketmine\\item\\VanillaItems::AIR());$sender->sendMessage("§aListed {$item->getCount()} {$item->getName()} for {$price} coins.");return true;
			}
			if($sub==="buy"){
				if(!$sender instanceof Player||!isset($args[1])||!ctype_digit($args[1])){$sender->sendMessage("Usage: /ah buy <listing-id>");return true;}
				$id=(int)$args[1];$listing=$this->database->one("SELECT * FROM auctions WHERE id=?",[$id]);if($listing===null){$sender->sendMessage("§cListing not found.");return true;}if($listing["seller_uuid"]===$sender->getUniqueId()->toString()){$sender->sendMessage("§cYou cannot buy your own listing.");return true;}
				try{$root=(new \\pocketmine\\nbt\\LittleEndianNbtSerializer())->read(base64_decode((string)$listing["item_nbt"],true));$item=\\pocketmine\\item\\Item::nbtDeserialize($root->mustGetCompoundTag());}catch(\\Throwable){$sender->sendMessage("§cThis listing's item data could not be read.");return true;}
				if($item->isNull()||!$sender->getInventory()->canAddItem($item)){$sender->sendMessage("§cYour inventory is full or the item is unavailable.");return true;}
				$paid=$this->database->execute("UPDATE players SET coins=coins-? WHERE uuid=? AND coins>=?",[(int)$listing["price"],$sender->getUniqueId()->toString(),(int)$listing["price"]]);if($paid<1){$sender->sendMessage("§cYou don't have enough coins.");return true;}
				$this->database->execute("DELETE FROM auctions WHERE id=?",[$id]);$sellerPaid=$this->creditUuid((string)$listing["seller_uuid"],(int)$listing["price"]);$sender->getInventory()->addItem($item);$sender->sendMessage("§aPurchased listing #{$id}.");$seller=$this->getServer()->getPlayerByUUID($this->uuidFromString($listing["seller_uuid"]));$seller?->sendMessage("§aYour auction #{$id} sold for {$sellerPaid} coins.");return true;
			}
			if($sub==="cancel"){
				if(!$sender instanceof Player||!isset($args[1])||!ctype_digit($args[1])){$sender->sendMessage("Usage: /ah cancel <listing-id>");return true;}$id=(int)$args[1];$listing=$this->database->one("SELECT * FROM auctions WHERE id=? AND seller_uuid=?",[$id,$sender->getUniqueId()->toString()]);if($listing===null){$sender->sendMessage("§cYour listing wasn't found.");return true;}try{$root=(new \\pocketmine\\nbt\\LittleEndianNbtSerializer())->read(base64_decode((string)$listing["item_nbt"],true));$item=\\pocketmine\\item\\Item::nbtDeserialize($root->mustGetCompoundTag());}catch(\\Throwable){$sender->sendMessage("§cItem data could not be read; listing kept safe.");return true;}if(!$sender->getInventory()->canAddItem($item)){$sender->sendMessage("§cMake room in your inventory first.");return true;}$this->database->execute("DELETE FROM auctions WHERE id=?",[$id]);$sender->getInventory()->addItem($item);$sender->sendMessage("§aListing cancelled and item returned.");return true;
			}
			if($sender instanceof Player){
				$sender->sendForm(new AuctionHouseForm($this));
				return true;
			}
			$rows=$this->database->all("SELECT id,seller_name,item_name,item_count,price FROM auctions ORDER BY created_at DESC LIMIT 10");$sender->sendMessage("§6Auction House §8• §f/ah sell <price>, /ah buy <id>, /ah cancel <id>");foreach($rows as $r){$sender->sendMessage("§e#{$r['id']} §f{$r['item_count']}x {$r['item_name']} §8• §7{$r['seller_name']} §8• §6{$r['price']} coins");}return true;
		}
		if($name === "crate"){
			if(!$sender instanceof Player){$sender->sendMessage("Use this in game.");return true;}
			if(strtolower($args[0] ?? "") !== "open"){$sender->sendForm(new CrateForm($this, $sender));return true;}
			$keys=$this->crateKeys($sender);if($keys<1){$sender->sendMessage("§cYou need a crate key. Staff can grant one with /keygive.");return true;}$rewards=$this->getConfig()->get("crate-rewards",[250,500,1000,2500]);if(!is_array($rewards)||$rewards===[]){$sender->sendMessage("§cCrate rewards are not configured.");return true;}$this->database->execute("UPDATE players SET crate_keys=crate_keys-1 WHERE uuid=? AND crate_keys>0",[$sender->getUniqueId()->toString()]);$reward=(int)$rewards[array_rand($rewards)];$paid=$this->credit($sender,$reward);$sender->sendMessage("§6Crate opened! §aYou won {$paid} coins.");$this->audit($sender->getName(),"crate.open","coins=".$paid);return true;
		}
		if($name === "keygive"){
			$target=isset($args[0])?$this->getServer()->getPlayerExact($args[0]):null;$count=max(1,min(100,(int)($args[1]??1)));if(!$sender->hasPermission("emberfront.staff.moderate")||$target===null){$sender->sendMessage("Usage: /keygive <online player> [count]");return true;}$this->database->execute("UPDATE players SET crate_keys=crate_keys+? WHERE uuid=?",[$count,$target->getUniqueId()->toString()]);$target->sendMessage("§6You received {$count} crate key(s).");$sender->sendMessage("§aGranted {$count} crate key(s).");$this->audit($sender->getName(),"crate.keygive",$target->getName()." x".$count);return true;
		}
		if($name === "setrank"){
			$target=isset($args[0])?$this->getServer()->getPlayerExact($args[0]):null;$rank=strtolower($args[1]??"");$allowed=["member","vip","mvp","elite","legend","youtube","helper","moderator","admin","owner"];if(!$sender->hasPermission("emberfront.admin.rank")||$target===null||!in_array($rank,$allowed,true)){$sender->sendMessage("Usage: /setrank <online player> <rank>");return true;}$this->database->execute("UPDATE players SET rank=? WHERE uuid=?",[$rank,$target->getUniqueId()->toString()]);$this->applyRank($target);$this->audit($sender->getName(),"rank.set",$target->getName()."=".$rank);$sender->sendMessage("§aRank updated.");$target->sendMessage("§aYour rank is now ".strtoupper($rank).".");return true;
		}
		if($name === "stafflogs"){
			if(!$sender->hasPermission("emberfront.staff.logs")){ $sender->sendMessage("§cNo permission."); return true; }
			$limit = max(1, min(20, (int) ($args[0] ?? 10)));
			$rows = $this->database->all("SELECT actor, action, details, created_at FROM audit_log ORDER BY id DESC LIMIT " . $limit);
			$sender->sendMessage("§6Recent staff and server actions:");
			if($rows === []){ $sender->sendMessage("§7No audit entries yet."); return true; }
			foreach($rows as $row){
				$time = date("m-d H:i", (int) $row["created_at"]);
				$sender->sendMessage("§8[{$time}] §e{$row['actor']} §7{$row['action']} §f{$row['details']}");
			}
			return true;
		}
		if(in_array($name,["ban","unban","mute","unmute","warn","kick","freeze","unfreeze"],true)){
			if(!$sender->hasPermission("emberfront.staff.moderate")){ $sender->sendMessage("§cNo permission.");return true; }$targetName=strtolower($args[0]??"");if($targetName===""){$sender->sendMessage("Usage: /{$name} <player> [reason]");return true;}$target=$this->getServer()->getPlayerExact($targetName);$reason=implode(" ",array_slice($args,1))?:"No reason provided";$staff=$sender->getName();
			if($name==="kick"){if($target){$target->kick("§cKicked: {$reason}");}$this->audit($staff,"kick",$targetName." ".$reason);$sender->sendMessage("§eKick recorded.");return true;}
			if($name==="freeze"||$name==="unfreeze"){if($target){if($name==="freeze"){$this->frozen[$target->getUniqueId()->toString()]=true;$target->sendMessage("§cA moderator has frozen you.");}else{unset($this->frozen[$target->getUniqueId()->toString()]);$target->sendMessage("§aYou are unfrozen.");}}$sender->sendMessage("§eFreeze action applied if online.");$this->audit($staff,$name,$targetName);return true;}
			if($name==="warn"){$this->database->execute("INSERT INTO warnings(target_name,reason,staff_name,created_at) VALUES(?,?,?,?)",[$targetName,$reason,$staff,time()]);if($target){$target->sendMessage("§cWarning: {$reason}");}$sender->sendMessage("§eWarning recorded.");$this->audit($staff,"warn",$targetName." ".$reason);return true;}
			$kind=($name==="ban"||$name==="unban")?"ban":"mute";if($name==="unban"||$name==="unmute"){$this->database->execute("DELETE FROM punishments WHERE name=? AND kind=?",[$targetName,$kind]);$sender->sendMessage("§aPunishment removed.");}else{$this->database->execute("INSERT OR REPLACE INTO punishments(name,kind,expires_at,reason,staff_name,created_at) VALUES(?,?,0,?,?,?)",[$targetName,$kind,$reason,$staff,time()]);if($kind==="ban"&&$target){$target->kick("§cBanned: {$reason}");}if($kind==="mute"&&$target){$target->sendMessage("§cYou were muted: {$reason}");}$sender->sendMessage("§ePunishment applied.");}$this->audit($staff,$name,$targetName." ".$reason);return true;
		}
		if($name === "announce"){
			if(!$sender->hasPermission("emberfront.admin.announce")){$sender->sendMessage("§cNo permission.");return true;}$this->getServer()->broadcastMessage("§8[§6ANNOUNCEMENT§8] §e".implode(" ",$args));$this->audit($sender->getName(),"announce",implode(" ",$args));return true;
		}
		$sender->sendMessage("§cThis command is not available.");return true;
	}

	private function factionTop() : string{ $rows=$this->factionService->top();if($rows===[]){return "No factions yet.";}$out="§6Faction Top";foreach($rows as $i=>$r){$out.="\n§e".($i+1).". §f{$r['name']} §8• §7Power {$r['power']} §8• §7Land {$r['land']}";}return $out; }
	private function factionInfo(string $name, ?Player $viewer = null) : string{ if($name === "" && $viewer !== null){ $member = $this->factionService->member($viewer->getUniqueId()->toString()); $name = (string) ($member["faction_name"] ?? ""); } if($name === ""){return "You are not in a faction. Use /f create <name> or /f info <faction>.";} $r=$this->factionService->info($name);if($r===null){return "Faction not found.";}$members=array_map(static fn(array $m):string=>$m["name"]." (".$m["rank"].")",$r["members"]);return "§6Faction {$r['name']} §8• §7Power {$r['power']} §8• §7Land {$r['land']}\n§7Members: ".implode(", ",$members); }
}
