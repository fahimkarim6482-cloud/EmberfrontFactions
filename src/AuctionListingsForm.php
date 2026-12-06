<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class AuctionListingsForm implements Form{
	/** @var array<int, array<string, mixed>> */
	private array $listings;

	public function __construct(private Main $plugin, Player $player){
		$this->listings = $plugin->db()->all(
			"SELECT id, item_name, item_count, price FROM auctions WHERE seller_uuid = ? ORDER BY created_at DESC LIMIT 20",
			[$player->getUniqueId()->toString()]
		);
	}

	public function jsonSerialize() : array{
		$buttons = array_map(static fn(array $listing) : array => [
			"text" => "§cCancel #{$listing['id']} §f{$listing['item_count']}x {$listing['item_name']}\n§7Price: §6{$listing['price']} coins"
		], $this->listings);
		if($buttons === []){
			$buttons[] = ["text" => "§7You have no active listings"];
		}
		$buttons[] = ["text" => "§aRefresh my listings"];
		$buttons[] = ["text" => "§8Back to Auction House"];
		return [
			"type" => "form",
			"title" => "§6§lMY AUCTION LISTINGS",
			"content" => "§7Tap one of your items to cancel it. The item returns to your inventory when there is room.",
			"buttons" => $buttons
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if(!is_int($data)){
			return;
		}
		if(isset($this->listings[$data])){
			$this->plugin->getServer()->dispatchCommand($player, "ah cancel " . (int) $this->listings[$data]["id"]);
		}elseif($data === max(1, count($this->listings))){
			$this->plugin->getServer()->dispatchCommand($player, "ah own");
		}elseif($data === max(1, count($this->listings)) + 1){
			$this->plugin->getServer()->dispatchCommand($player, "ah");
		}
	}
}
