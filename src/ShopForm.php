<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class ShopForm implements Form{
	private const PRODUCTS = ["bread" => "Bread", "iron_ingot" => "Iron Ingot", "gold_ingot" => "Gold Ingot"];

	/** @var array<string, int> */
	private array $available = [];

	public function __construct(private Main $plugin){}

	public function jsonSerialize() : array{
		$prices = $this->plugin->getConfig()->getNested("shop.items", []);
		$buttons = [];
		foreach(self::PRODUCTS as $key => $label){
			$price = (int) ($prices[$key] ?? 0);
			if($price > 0){
				$this->available[$key] = $price;
				$buttons[] = ["text" => "§aBuy {$label}\n§7{$price} coins each"];
			}
		}
		$buttons[] = ["text" => "§eSell item in hand\n§7Wheat, crops, iron or gold"];
		$buttons[] = ["text" => "§cClose"];
		return [
			"type" => "form",
			"title" => "§6§lPLAYER SHOP",
			"content" => "§7Choose an item to buy one at the listed price, or sell a supported stack from your hand.",
			"buttons" => $buttons
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if(!is_int($data)){ return; }
		$items = array_keys($this->available);
		if(isset($items[$data])){
			$this->plugin->getServer()->dispatchCommand($player, "buy " . $items[$data] . " 1");
			return;
		}
		if($data === count($items)){
			$this->plugin->getServer()->dispatchCommand($player, "sell hand");
		}
	}
}
