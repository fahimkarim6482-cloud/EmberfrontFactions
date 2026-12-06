<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class MissionForm implements Form{
	private int $progress;
	private int $goal;
	private int $reward;
	private bool $claimed;

	public function __construct(private Main $plugin, Player $player){
		$row = $plugin->db()->one("SELECT mission_kills, mission_claimed FROM players WHERE uuid = ?", [$player->getUniqueId()->toString()]) ?? [];
		$this->progress = (int) ($row["mission_kills"] ?? 0);
		$this->goal = max(1, (int) $plugin->getConfig()->getNested("mission.kills", 5));
		$this->reward = max(0, (int) $plugin->getConfig()->getNested("mission.reward", 250));
		$this->claimed = (int) ($row["mission_claimed"] ?? 0) === 1;
	}

	public function jsonSerialize() : array{
		$complete = $this->progress >= $this->goal;
		$status = $this->claimed ? "§aReward claimed today" : ($complete ? "§aMission complete!" : "§eIn progress");
		$buttons = [];
		if(!$this->claimed && $complete){
			$buttons[] = ["text" => "§aClaim {$this->reward} coins"];
		}else{
			$buttons[] = ["text" => $this->claimed ? "§8Reward already claimed" : "§eKeep playing"];
		}
		$buttons[] = ["text" => "§7Refresh progress"];
		return [
			"type" => "form",
			"title" => "§6§lDAILY MISSION",
			"content" => "§7Get §f{$this->goal} player kills §7today.\n\n{$status}\n§7Progress: §e{$this->progress}§7/§e{$this->goal}\n§7Reward: §6{$this->reward} coins",
			"buttons" => $buttons
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if($data === 0 && !$this->claimed && $this->progress >= $this->goal){
			$this->plugin->getServer()->dispatchCommand($player, "mission claim");
		}elseif($data === 1){
			$this->plugin->getServer()->dispatchCommand($player, "mission");
		}
	}
}
