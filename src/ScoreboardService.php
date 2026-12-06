<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\network\mcpe\protocol\RemoveObjectivePacket;
use pocketmine\network\mcpe\protocol\SetDisplayObjectivePacket;
use pocketmine\network\mcpe\protocol\SetScorePacket;
use pocketmine\network\mcpe\protocol\types\ScorePacketEntry;
use pocketmine\player\Player;

final class ScoreboardService{
	private const OBJECTIVE = "emberfront_sidebar";
	/** @var array<string, string> */
	private array $lastPayload = [];

	public function __construct(private Main $plugin){}

	public function show(Player $player) : void{
		$player->getNetworkSession()->sendDataPacket(SetDisplayObjectivePacket::create(
			SetDisplayObjectivePacket::DISPLAY_SLOT_SIDEBAR,
			self::OBJECTIVE,
			(string) $this->plugin->getConfig()->get("server-name", "EMBERFRONT"),
			"dummy",
			SetDisplayObjectivePacket::SORT_ORDER_DESCENDING
		));
		$this->update($player, true);
	}

	public function update(Player $player, bool $force = false) : void{
		if(!$this->plugin->getConfig()->getNested("scoreboard.enabled", true)){
			$this->remove($player);
			return;
		}
		$uuid = $player->getUniqueId()->toString();
		$row = $this->plugin->db()->one("SELECT coins, kills, deaths, season_kills, power, rank FROM players WHERE uuid = ?", [$uuid]);
		if($row === null){
			return;
		}
		$member = $this->plugin->factions()->member($uuid);
		$faction = $member === null ? "§7None" : "§6" . $member["faction_name"];
		$rank = strtoupper((string) ($row["rank"] ?? "member"));
		$lines = [
			"§7Rank: §f" . $rank,
			"§7Faction: " . $faction,
			"§7Coins: §6" . number_format((int) $row["coins"]),
			"§7Kills: §c" . (int) $row["kills"],
			"§7Season Kills: §d" . (int) $row["season_kills"],
			"§7Deaths: §c" . (int) $row["deaths"],
			"§7Power: §e" . (int) $row["power"] . "/10",
			"§7Online: §a" . count($this->plugin->getServer()->getOnlinePlayers())
		];
		$payload = implode("\n", $lines);
		if(!$force && ($this->lastPayload[$uuid] ?? null) === $payload){
			return;
		}
		$this->lastPayload[$uuid] = $payload;
		$entries = [];
		foreach($lines as $index => $line){
			$entry = new ScorePacketEntry();
			$entry->scoreboardId = $index + 1;
			$entry->objectiveName = self::OBJECTIVE;
			$entry->score = count($lines) - $index;
			$entry->type = ScorePacketEntry::TYPE_FAKE_PLAYER;
			$entry->actorUniqueId = null;
			$entry->customName = $line;
			$entries[] = $entry;
		}
		$player->getNetworkSession()->sendDataPacket(SetScorePacket::create(SetScorePacket::TYPE_CHANGE, $entries));
	}

	public function remove(Player $player) : void{
		unset($this->lastPayload[$player->getUniqueId()->toString()]);
		$player->getNetworkSession()->sendDataPacket(RemoveObjectivePacket::create(self::OBJECTIVE));
	}
}
