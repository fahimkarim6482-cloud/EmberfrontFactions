<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class AuctionSellForm implements Form{
	public function jsonSerialize() : array{
		return [
			"type" => "custom_form",
			"title" => "§6List Item for Sale",
			"content" => [
				["type" => "label", "text" => "Your held item will be removed and stored in the Auction House. Price must be between 1 and 100,000,000 coins."],
				["type" => "input", "text" => "Total price", "placeholder" => "Example: 250", "default" => ""]
			]
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if(!is_array($data) || !isset($data[1]) || !is_string($data[1]) || !ctype_digit($data[1])){
			$player->sendMessage("§cEnter a whole number for the listing price.");
			return;
		}
		$price = (int) $data[1];
		if($price < 1 || $price > 100000000){
			$player->sendMessage("§cPrice must be between 1 and 100,000,000 coins.");
			return;
		}
		$player->getServer()->dispatchCommand($player, "ah sell " . $price);
	}
}
