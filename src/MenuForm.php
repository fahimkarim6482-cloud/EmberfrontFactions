<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class MenuForm implements Form{
	private const COMMANDS = [
		"/f help",
		"/daily",
		"/mission",
		"/ah",
		"/stats",
		"/arena",
		"/spawn"
	];

	public function __construct(private Main $plugin){}

	public function jsonSerialize() : array{
		return [
			"type" => "form",
			"title" => "§6§lEMBERFRONT",
			"content" => "§7Factions SMP\nChoose where you want to go.",
			"buttons" => array_map(static fn(string $label) : array => ["text" => $label], [
				"Faction commands",
				"Daily reward",
				"Daily mission",
				"Auction House",
				"My stats",
				"PvP arena",
				"Server spawn"
			])
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if(!is_int($data) || !isset(self::COMMANDS[$data])){
			return;
		}
		$this->plugin->getServer()->dispatchCommand($player, substr(self::COMMANDS[$data], 1));
	}
}
