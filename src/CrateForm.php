<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class CrateForm implements Form{
	public function __construct(private Main $plugin, private Player $viewer){}

	public function jsonSerialize() : array{
		$rewards = $this->plugin->getConfig()->get("crate-rewards", [250, 500, 1000, 2500]);
		$rewardText = is_array($rewards) && $rewards !== [] ? implode(", ", array_map(static fn($reward) : string => number_format((int) $reward), $rewards)) : "Not configured";
		return [
			"type" => "form",
			"title" => "§6§lEMBER CRATE",
			"content" => "§7Your keys: §e" . $this->plugin->crateKeys($this->viewer) . "\n§7Possible coin rewards: §a" . $rewardText . "\n\n§8One key is used per opening.",
			"buttons" => [["text" => "§aOpen a crate"], ["text" => "§cClose"]]
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if($data === 0){
			$this->plugin->getServer()->dispatchCommand($player, "crate open");
		}
	}
}
