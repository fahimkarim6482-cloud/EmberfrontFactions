<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class FactionInviteForm implements Form{
	/** @var list<string> */
	private array $playerUuids = [];
	/** @var list<string> */
	private array $playerNames = [];

	public function __construct(private Main $plugin, Player $inviter){
		foreach($plugin->getServer()->getOnlinePlayers() as $online){
			if($online->getUniqueId()->equals($inviter->getUniqueId())){ continue; }
			$this->playerUuids[] = $online->getUniqueId()->toString();
			$this->playerNames[] = $online->getName();
		}
	}

	public function jsonSerialize() : array{
		if($this->playerNames === []){
			return ["type" => "form", "title" => "§6Invite a Player", "content" => "§7There are no other players online to invite.", "buttons" => [["text" => "§8Close"]]];
		}
		return [
			"type" => "custom_form",
			"title" => "§6Invite a Player",
			"content" => [
				["type" => "label", "text" => "Invites expire after two minutes."],
				["type" => "dropdown", "text" => "Online player", "options" => $this->playerNames, "default" => 0]
			]
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if(!is_array($data) || !isset($data[1]) || !is_int($data[1]) || !isset($this->playerUuids[$data[1]])){
			return;
		}
		$target = $this->plugin->getServer()->getPlayerByUUID($this->plugin->uuidFromString($this->playerUuids[$data[1]]));
		if($target === null){
			$player->sendMessage("§cThat player is no longer online. Open the invite form again.");
			return;
		}
		$player->sendMessage($this->plugin->factions()->invite($player, $target));
	}
}
