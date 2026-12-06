<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class FactionCreateForm implements Form{
	public function jsonSerialize() : array{
		return [
			"type" => "custom_form",
			"title" => "§6Create a Faction",
			"content" => [
				["type" => "label", "text" => "Choose a name for your team. Use 3–16 letters, numbers, or underscores."],
				["type" => "input", "text" => "Faction name", "placeholder" => "Example: EmberGuard", "default" => ""]
			]
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if(!is_array($data) || !isset($data[1]) || !is_string($data[1])){
			return;
		}
		$name = trim($data[1]);
		if(!preg_match('/^[A-Za-z0-9_]{3,16}$/', $name)){
			$player->sendMessage("§cFaction names must be 3–16 letters, numbers, or underscores.");
			return;
		}
		$player->getServer()->dispatchCommand($player, "f create " . $name);
	}
}
