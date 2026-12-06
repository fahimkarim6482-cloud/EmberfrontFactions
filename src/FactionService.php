<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\player\Player;

final class FactionService{
	public function __construct(private Main $plugin, private Database $db){}

	public function member(string $uuid) : ?array{
		return $this->db->one("SELECT m.*, f.name AS faction_name, f.leader_uuid FROM faction_members m JOIN factions f ON f.id = m.faction_id WHERE m.uuid = ?", [$uuid]);
	}

	public function factionByName(string $name) : ?array{
		return $this->db->one("SELECT * FROM factions WHERE name = ?", [$name]);
	}

	public function create(Player $player, string $name) : string{
		$name = trim($name);
		if(!preg_match('/^[A-Za-z0-9_]{3,16}$/', $name)){
			return "Faction names must be 3–16 letters, numbers, or underscores.";
		}
		if($this->member($player->getUniqueId()->toString()) !== null){
			return "Leave your current faction first.";
		}
		if($this->factionByName($name) !== null){
			return "That faction name is already taken.";
		}
		$this->db->execute("INSERT INTO factions(name, leader_uuid, created_at) VALUES(?, ?, ?)", [$name, $player->getUniqueId()->toString(), time()]);
		$id = $this->db->lastInsertId();
		$this->db->execute("INSERT INTO faction_members(uuid, name, faction_id, rank, joined_at) VALUES(?, ?, ?, 'Leader', ?)", [$player->getUniqueId()->toString(), $player->getName(), $id, time()]);
		$this->plugin->audit($player->getName(), "faction.create", $name);
		return "Faction §6{$name}§r created.";
	}

	public function invite(Player $player, Player $target) : string{
		$member = $this->member($player->getUniqueId()->toString());
		if($member === null || !$this->canManage($member)){
			return "You need Officer rank or higher in a faction to invite.";
		}
		if($this->member($target->getUniqueId()->toString()) !== null){
			return "That player is already in a faction.";
		}
		$this->db->execute("INSERT OR REPLACE INTO faction_invites(uuid, faction_id, inviter_uuid, expires_at) VALUES(?, ?, ?, ?)", [$target->getUniqueId()->toString(), $member["faction_id"], $player->getUniqueId()->toString(), time() + 120]);
		$target->sendMessage("§eYou were invited to §6{$member['faction_name']}§e. Type §f/f accept§e within 2 minutes.");
		return "Invite sent to {$target->getName()}.";
	}

	public function accept(Player $player) : string{
		$uuid = $player->getUniqueId()->toString();
		if($this->member($uuid) !== null){
			return "Leave your current faction first.";
		}
		$invite = $this->db->one("SELECT i.*, f.name FROM faction_invites i JOIN factions f ON f.id = i.faction_id WHERE i.uuid = ? AND i.expires_at > ?", [$uuid, time()]);
		if($invite === null){
			return "You have no active faction invites.";
		}
		$this->db->execute("INSERT INTO faction_members(uuid, name, faction_id, rank, joined_at) VALUES(?, ?, ?, 'Member', ?)", [$uuid, $player->getName(), $invite["faction_id"], time()]);
		$this->db->execute("DELETE FROM faction_invites WHERE uuid = ?", [$uuid]);
		$this->broadcast((int) $invite["faction_id"], "§a{$player->getName()} joined the faction.");
		return "You joined §6{$invite['name']}§r.";
	}

	public function leave(Player $player) : string{
		$uuid = $player->getUniqueId()->toString();
		$member = $this->member($uuid);
		if($member === null){
			return "You are not in a faction.";
		}
		$count = (int) ($this->db->one("SELECT COUNT(*) AS n FROM faction_members WHERE faction_id = ?", [$member["faction_id"]])["n"] ?? 0);
		if($member["rank"] === "Leader" && $count > 1){
			return "Transfer leadership with /f leader <player>, or disband with /f disband.";
		}
		$this->db->execute("DELETE FROM faction_members WHERE uuid = ?", [$uuid]);
		if($member["rank"] === "Leader"){
			$this->db->execute("DELETE FROM factions WHERE id = ?", [$member["faction_id"]]);
		}
		$this->broadcast((int) $member["faction_id"], "§e{$player->getName()} left the faction.");
		return "You left the faction.";
	}

	public function kick(Player $player, Player $target) : string{
		$actor = $this->member($player->getUniqueId()->toString());
		$victim = $this->member($target->getUniqueId()->toString());
		if($actor === null || $victim === null || (int) $actor["faction_id"] !== (int) $victim["faction_id"]){
			return "That player is not in your faction.";
		}
		if(!$this->canManage($actor) || $victim["rank"] === "Leader" || $this->rankPower($actor["rank"]) <= $this->rankPower($victim["rank"])){
			return "You cannot kick that faction member.";
		}
		$this->db->execute("DELETE FROM faction_members WHERE uuid = ?", [$target->getUniqueId()->toString()]);
		$this->broadcast((int) $actor["faction_id"], "§e{$target->getName()} was removed from the faction.");
		$target->sendMessage("§cYou were removed from your faction.");
		return "Removed {$target->getName()} from the faction.";
	}

	public function promote(Player $player, Player $target, bool $leaderTransfer = false) : string{
		$actor = $this->member($player->getUniqueId()->toString());
		$victim = $this->member($target->getUniqueId()->toString());
		if($actor === null || $victim === null || (int) $actor["faction_id"] !== (int) $victim["faction_id"]){
			return "That player is not in your faction.";
		}
		if($leaderTransfer){
			if($actor["rank"] !== "Leader" || $victim["rank"] !== "Co-Leader"){
				return "Only the Leader can transfer leadership to a Co-Leader.";
			}
			$this->db->execute("UPDATE faction_members SET rank = 'Co-Leader' WHERE uuid = ?", [$player->getUniqueId()->toString()]);
			$this->db->execute("UPDATE faction_members SET rank = 'Leader' WHERE uuid = ?", [$target->getUniqueId()->toString()]);
			$this->db->execute("UPDATE factions SET leader_uuid = ? WHERE id = ?", [$target->getUniqueId()->toString(), $actor["faction_id"]]);
			return "Leadership transferred to {$target->getName()}.";
		}
		if($actor["rank"] !== "Leader" && $actor["rank"] !== "Co-Leader"){
			return "Only the Leader or Co-Leader can change ranks.";
		}
		$next = ["Member" => "Officer", "Officer" => "Co-Leader", "Co-Leader" => "Leader"];
		$rank = $next[$victim["rank"]] ?? null;
		if($rank === null || $rank === "Leader" || ($actor["rank"] !== "Leader" && $rank === "Co-Leader")){
			return "That member cannot be promoted further.";
		}
		$this->db->execute("UPDATE faction_members SET rank = ? WHERE uuid = ?", [$rank, $target->getUniqueId()->toString()]);
		return "{$target->getName()} is now {$rank}.";
	}

	public function claim(Player $player) : string{
		$member = $this->member($player->getUniqueId()->toString());
		if($member === null || !$this->canManage($member)){
			return "You need Officer rank or higher to claim land.";
		}
		$world = $player->getWorld()->getFolderName();
		$x = $player->getPosition()->getFloorX() >> 4;
		$z = $player->getPosition()->getFloorZ() >> 4;
		$current = $this->db->one("SELECT faction_id FROM claims WHERE world = ? AND chunk_x = ? AND chunk_z = ?", [$world, $x, $z]);
		if($current !== null){
			return (int) $current["faction_id"] === (int) $member["faction_id"] ? "Your faction already owns this chunk." : "This chunk is already claimed.";
		}
		$count = (int) ($this->db->one("SELECT COUNT(*) AS n FROM claims WHERE faction_id = ?", [$member["faction_id"]])["n"] ?? 0);
		$powerRow = $this->db->one("SELECT COALESCE(SUM(p.power), 0) AS power FROM faction_members m LEFT JOIN players p ON p.uuid = m.uuid WHERE m.faction_id = ?", [$member["faction_id"]]);
		$maxClaims = max(1, (int) floor((float) ($powerRow["power"] ?? 0)));
		if($count >= $maxClaims){
			return "Your faction needs more power before it can claim another chunk.";
		}
		$this->db->execute("INSERT INTO claims(world, chunk_x, chunk_z, faction_id, claimed_at) VALUES(?, ?, ?, ?, ?)", [$world, $x, $z, $member["faction_id"], time()]);
		return "Chunk claimed. Your faction controls {$count + 1}/{$maxClaims} chunks.";
	}

	public function map(Player $player) : string{
		$member = $this->member($player->getUniqueId()->toString());
		$world = $player->getWorld()->getFolderName();
		$centerX = $player->getPosition()->getFloorX() >> 4;
		$centerZ = $player->getPosition()->getFloorZ() >> 4;
		$ownFaction = $member !== null ? (int) $member["faction_id"] : 0;
		$claims = [];
		foreach($this->db->all("SELECT c.chunk_x, c.chunk_z, c.faction_id FROM claims c WHERE c.world = ? AND c.chunk_x BETWEEN ? AND ? AND c.chunk_z BETWEEN ? AND ?", [$world, $centerX - 2, $centerX + 2, $centerZ - 2, $centerZ + 2]) as $claim){
			$claims[(int) $claim["chunk_x"]][(int) $claim["chunk_z"]] = (int) $claim["faction_id"];
		}
		$relations = [];
		if($ownFaction > 0){
			foreach($this->db->all("SELECT other_id, relation FROM relations WHERE faction_id = ?", [$ownFaction]) as $relation){
				$relations[(int) $relation["other_id"]] = (string) $relation["relation"];
			}
		}
		$lines = ["§6Claim map §7(North ↑, you are §eX§7)"];
		for($z = $centerZ - 2; $z <= $centerZ + 2; ++$z){
			$line = [];
			for($x = $centerX - 2; $x <= $centerX + 2; ++$x){
				if($x === $centerX && $z === $centerZ){
					$line[] = "§eX";
					continue;
				}
				$factionId = $claims[$x][$z] ?? 0;
				$line[] = match(true){
					$factionId === 0 => "§8.",
					$factionId === $ownFaction && $ownFaction > 0 => "§aY",
					($relations[$factionId] ?? "") === "ally" => "§bA",
					($relations[$factionId] ?? "") === "enemy" => "§cE",
					default => "§7O"
				};
			}
			$lines[] = implode(" ", $line);
		}
		$lines[] = "§aY §7Your faction  §bA §7Ally  §cE §7Enemy  §7O §7Other  §8. §7Unclaimed";
		return implode("\n", $lines);
	}

	public function unclaim(Player $player, bool $all = false) : string{
		$member = $this->member($player->getUniqueId()->toString());
		if($member === null || !$this->canManage($member)){
			return "You need Officer rank or higher to unclaim land.";
		}
		if($all){
			if($member["rank"] !== "Leader" && $member["rank"] !== "Co-Leader"){
				return "Only the Leader or Co-Leader can unclaim all land.";
			}
			$this->db->execute("DELETE FROM claims WHERE faction_id = ?", [$member["faction_id"]]);
			return "All faction land was unclaimed.";
		}
		$world = $player->getWorld()->getFolderName();
		$x = $player->getPosition()->getFloorX() >> 4;
		$z = $player->getPosition()->getFloorZ() >> 4;
		$removed = $this->db->execute("DELETE FROM claims WHERE world = ? AND chunk_x = ? AND chunk_z = ? AND faction_id = ?", [$world, $x, $z, $member["faction_id"]]);
		return $removed > 0 ? "Chunk unclaimed." : "Your faction does not own this chunk.";
	}

	public function setHome(Player $player) : string{
		$member = $this->member($player->getUniqueId()->toString());
		if($member === null || !$this->canManage($member)){
			return "You need Officer rank or higher to set the faction home.";
		}
		$pos = $player->getPosition();
		$this->db->execute("UPDATE factions SET home_world = ?, home_x = ?, home_y = ?, home_z = ? WHERE id = ?", [$player->getWorld()->getFolderName(), $pos->x, $pos->y, $pos->z, $member["faction_id"]]);
		return "Faction home set.";
	}

	public function teleportHome(Player $player) : string{
		if($this->plugin->isCombatTagged($player)){
			return "§cYou cannot teleport while combat tagged.";
		}
		$member = $this->member($player->getUniqueId()->toString());
		if($member === null){
			return "You are not in a faction.";
		}
		$faction = $this->db->one("SELECT * FROM factions WHERE id = ?", [$member["faction_id"]]);
		if($faction === null || $faction["home_world"] === "" || $faction["home_x"] === null){
			return "Your faction has no home set.";
		}
		$world = $this->plugin->getServer()->getWorldManager()->getWorldByName($faction["home_world"]);
		if($world === null){
			return "The faction home world is not loaded.";
		}
		$player->teleport(new \pocketmine\world\Position((float) $faction["home_x"], (float) $faction["home_y"], (float) $faction["home_z"], $world));
		return "Teleported to your faction home.";
	}

	public function relation(Player $player, string $targetName, string $relation) : string{
		$actor = $this->member($player->getUniqueId()->toString());
		$target = $this->factionByName($targetName);
		if($actor === null || !$this->canManage($actor) || $target === null){
			return "You need Officer rank and a valid target faction.";
		}
		$a = (int) $actor["faction_id"];
		$b = (int) $target["id"];
		if($a === $b){
			return "You cannot set a relation with your own faction.";
		}
		if(!in_array($relation, ["ally", "enemy", "neutral"], true)){
			return "Relation must be ally, enemy, or neutral.";
		}
		if($relation === "neutral"){
			$this->db->execute("DELETE FROM relations WHERE (faction_id = ? AND other_id = ?) OR (faction_id = ? AND other_id = ?)", [$a, $b, $b, $a]);
		}else{
			$this->db->execute("INSERT OR REPLACE INTO relations(faction_id, other_id, relation) VALUES(?, ?, ?)", [$a, $b, $relation]);
			$this->db->execute("INSERT OR REPLACE INTO relations(faction_id, other_id, relation) VALUES(?, ?, ?)", [$b, $a, $relation]);
		}
		return "Relation with {$target['name']} set to {$relation}.";
	}

	public function isFriendly(string $uuidA, string $uuidB) : bool{
		$a = $this->member($uuidA);
		$b = $this->member($uuidB);
		if($a === null || $b === null){
			return false;
		}
		if((int) $a["faction_id"] === (int) $b["faction_id"]){
			return true;
		}
		$relation = $this->db->one("SELECT relation FROM relations WHERE faction_id = ? AND other_id = ?", [$a["faction_id"], $b["faction_id"]]);
		return ($relation["relation"] ?? "") === "ally";
	}

	public function claimOwner(string $world, int $x, int $z) : ?array{
		return $this->db->one("SELECT f.id, f.name FROM claims c JOIN factions f ON f.id = c.faction_id WHERE c.world = ? AND c.chunk_x = ? AND c.chunk_z = ?", [$world, $x >> 4, $z >> 4]);
	}

	public function top() : array{
		return $this->db->all("SELECT f.name, COUNT(m.uuid) AS members, COALESCE(SUM(p.kills), 0) AS kills, COALESCE(SUM(p.power), 0) AS power, (SELECT COUNT(*) FROM claims c WHERE c.faction_id = f.id) AS land FROM factions f LEFT JOIN faction_members m ON m.faction_id = f.id LEFT JOIN players p ON p.uuid = m.uuid GROUP BY f.id ORDER BY power DESC, kills DESC LIMIT 10");
	}

	public function info(string $name) : ?array{
		$faction = $this->factionByName($name);
		if($faction === null){
			return null;
		}
		$faction["members"] = $this->db->all("SELECT name, rank FROM faction_members WHERE faction_id = ? ORDER BY CASE rank WHEN 'Leader' THEN 0 WHEN 'Co-Leader' THEN 1 WHEN 'Officer' THEN 2 ELSE 3 END, name COLLATE NOCASE", [$faction["id"]]);
		$faction["land"] = (int) ($this->db->one("SELECT COUNT(*) AS n FROM claims WHERE faction_id = ?", [$faction["id"]])["n"] ?? 0);
		$faction["power"] = (float) ($this->db->one("SELECT COALESCE(SUM(p.power), 0) AS p FROM faction_members m LEFT JOIN players p ON p.uuid = m.uuid WHERE m.faction_id = ?", [$faction["id"]])["p"] ?? 0);
		return $faction;
	}

	public function disband(Player $player) : string{
		$member = $this->member($player->getUniqueId()->toString());
		if($member === null || $member["rank"] !== "Leader"){
			return "Only the faction Leader can disband it.";
		}
		$this->broadcast((int) $member["faction_id"], "§cThe faction was disbanded by its Leader.");
		$this->db->execute("DELETE FROM factions WHERE id = ?", [$member["faction_id"]]);
		$this->plugin->audit($player->getName(), "faction.disband", $member["faction_name"]);
		return "Faction disbanded.";
	}

	public function broadcast(int $factionId, string $message) : void{
		foreach($this->db->all("SELECT uuid FROM faction_members WHERE faction_id = ?", [$factionId]) as $row){
			$player = $this->plugin->getServer()->getPlayerByUUID($this->plugin->uuidFromString($row["uuid"]));
			if($player !== null){
				$player->sendMessage("§8[§6Faction§8] §r" . $message);
			}
		}
	}

	private function canManage(array $member) : bool{
		return in_array($member["rank"], ["Leader", "Co-Leader", "Officer"], true);
	}

	private function rankPower(string $rank) : int{
		return ["Member" => 1, "Officer" => 2, "Co-Leader" => 3, "Leader" => 4][$rank] ?? 0;
	}
}
