<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class ArenaForm implements Form{
	public function __construct(private Main $plugin){}

	public function jsonSerialize() : array{
		$arena = $this->plugin->getConfig()->get("arena", null);
		$destination = is_array($arena) ? ((string) ($arena["world"] ?? "unknown world") . " · " . (int) ($arena["x"] ?? 0) . ", " . (int) ($arena["y"] ?? 0) . ", " . (int) ($arena["z"] ?? 0)) : "Not set up yet · ask staff to run /setarena";
		return [
			"type" => "form",
			"title" => "§c§lPVP ARENA",
			"content" => "§7Fight other players in the server arena.\n\n§7Destination: §f" . $destination . "\n\n§8Bring your own gear and be ready for combat.",
			"buttons" => [["text" => "§cEnter the arena"], ["text" => "§7Close"]]
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if($data === 0){
			$this->plugin->getServer()->dispatchCommand($player, "arena join");
		}
	}
}
