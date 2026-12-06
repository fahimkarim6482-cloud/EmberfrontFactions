<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class ActionMenuForm implements Form{
	/** @param array<string, string> $commands Button label => command */
	public function __construct(
		private Main $plugin,
		private string $title,
		private string $content,
		private array $commands
	){}

	public function jsonSerialize() : array{
		return [
			"type" => "form",
			"title" => $this->title,
			"content" => $this->content,
			"buttons" => array_map(static fn(string $label) : array => ["text" => $label], array_keys($this->commands))
		];
	}

	public function handleResponse(Player $player, $data) : void{
		$commands = array_values($this->commands);
		if(!is_int($data) || !isset($commands[$data])){
			return;
		}
		$thisCommand = ltrim($commands[$data], "/");
		$this->plugin->getServer()->dispatchCommand($player, $thisCommand);
	}
}
