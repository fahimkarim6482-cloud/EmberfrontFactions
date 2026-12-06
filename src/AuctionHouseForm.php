<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class AuctionHouseForm implements Form{
	/** @var array<int, array<string, mixed>> */
	private array $listings;

	public function __construct(private Main $plugin){
		$this->listings = $this->plugin->db()->all("SELECT id, seller_name, item_name, item_count, price FROM auctions ORDER BY created_at DESC LIMIT 10");
	}

	public function jsonSerialize() : array{
		$buttons = array_map(static fn(array $listing) : array => ["text" => "§e#{$listing['id']} §f{$listing['item_count']}x {$listing['item_name']}\n§7{$listing['seller_name']} §8• §6{$listing['price']} coins"], $this->listings);
		if($buttons === []){
			$buttons[] = ["text" => "§7No listings yet. Try again later."];
		}
		$buttons[] = ["text" => "§bMy listings"];
		$buttons[] = ["text" => "§aRefresh listings"];
		$buttons[] = ["text" => "§8Close"];
		return [
			"type" => "form",
			"title" => "§6§lAUCTION HOUSE",
			"content" => "§7Tap a listing to buy it. Your inventory and balance are checked before purchase.\n§8To sell the item in your hand, choose List held item from /menu or use /ah sell.",
			"buttons" => $buttons
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if(!is_int($data)){
			return;
		}
		if(isset($this->listings[$data])){
			$this->plugin->getServer()->dispatchCommand($player, "ah buy " . (int) $this->listings[$data]["id"]);
			return;
		}
		$myListingsIndex = max(1, count($this->listings));
		if($data === $myListingsIndex){
			$this->plugin->getServer()->dispatchCommand($player, "ah own");
		}elseif($data === $myListingsIndex + 1){
			$this->plugin->getServer()->dispatchCommand($player, "ah");
		}
	}
}
