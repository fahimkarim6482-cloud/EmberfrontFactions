<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class PlayerProfileForm implements Form{
	private array $stats;
	private ?array $member;
	private string $seasonName;

	public function __construct(private Main $plugin, Player $player){
		$uuid = $player->getUniqueId()->toString();
		$this->stats = $this->plugin->db()->one("SELECT coins, kills, deaths, season_kills, season_deaths, streak, best_streak, power, rank FROM players WHERE uuid = ?", [$uuid]) ?? [];
		$this->member = $this->plugin->factions()->member($uuid);
		$this->seasonName = (string) $this->plugin->getConfig()->getNested("season.name", "Season 1");
	}

	public function jsonSerialize() : array{
		$kills = (int) ($this->stats["kills"] ?? 0);
		$deaths = (int) ($this->stats["deaths"] ?? 0);
		$faction = $this->member === null ? "§7No faction" : "§6" . $this->member["faction_name"] . " §7(" . $this->member["rank"] . ")";
		$rankKey = strtolower((string) ($this->stats["rank"] ?? "member"));
		$rank = strtoupper($rankKey);
		$coinMultiplier = max(0.0, min(5.0, (float) $this->plugin->getConfig()->getNested("ranks." . $rankKey . ".coin-multiplier", 1.0)));
		$content = implode("\n", [
			"§7Rank: §f{$rank} §8• §7Faction: {$faction}",
			"§7Coin reward boost: §a×" . number_format($coinMultiplier, 2),
			"§6Lifetime PvP",
			"§7Kills: §c{$kills}   §7Deaths: §c{$deaths}   §7K/D: §f" . number_format($kills / max(1, $deaths), 2),
			"§7Best streak: §e" . (int) ($this->stats["best_streak"] ?? 0),
			"§6" . $this->seasonName,
			"§7Kills: §d" . (int) ($this->stats["season_kills"] ?? 0) . "   §7Deaths: §d" . (int) ($this->stats["season_deaths"] ?? 0),
			"§6Progression",
			"§7Current streak: §e" . (int) ($this->stats["streak"] ?? 0) . "   §7Power: §e" . (int) ($this->stats["power"] ?? 0) . "/10",
			"§7Balance: §6" . number_format((int) ($this->stats["coins"] ?? 0)) . " coins"
		]);
		return [
			"type" => "form",
			"title" => "§6§lPLAYER PROFILE",
			"content" => $content,
			"buttons" => [["text" => "§8Close"]]
		];
	}

	public function handleResponse(Player $player, $data) : void{}
}
