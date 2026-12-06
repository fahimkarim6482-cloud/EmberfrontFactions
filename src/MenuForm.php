<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\form\Form;
use pocketmine\player\Player;

final class MenuForm implements Form{
	public function __construct(private Main $plugin){}

	public function jsonSerialize() : array{
		return [
			"type" => "form",
			"title" => "§6§lEMBERFRONT",
			"content" => "§7Factions SMP\nChoose a category or quick action.",
			"buttons" => array_map(static fn(string $label) : array => ["text" => $label], [
				"Faction Hub",
				"Economy",
				"Daily Rewards",
				"PvP arena",
				"My stats",
				"Server spawn"
			])
		];
	}

	public function handleResponse(Player $player, $data) : void{
		if(!is_int($data) || $data < 0 || $data > 5){
			return;
		}
		$form = match($data){
			0 => new ActionMenuForm($this->plugin, "§6Faction Hub", "§7Manage your faction and territory.", [
				"Create a faction" => "/f create", "Invite an online player" => "/f invite", "My faction info" => "/f info", "Accept a pending invite" => "/f accept", "Faction help" => "/f help", "Nearby claim map" => "/f map", "Toggle faction chat" => "/f chat", "Claim this chunk" => "/f claim", "Unclaim this chunk" => "/f unclaim", "Set faction home here" => "/f sethome", "Go to faction home" => "/f home", "Faction leaderboard" => "/f top"
			]),
			1 => new ActionMenuForm($this->plugin, "§6Economy", "§7Your coins and the server market.", [
				"My balance" => "/balance", "Richest players" => "/baltop", "Top PvP players" => "/killtop", "Season ranking" => "/season top", "Open player shop" => "/shop", "Auction House" => "/ah", "My Auction listings" => "/ah own", "List item from hand" => "/ah sell"
			]),
			2 => new ActionMenuForm($this->plugin, "§6Daily Rewards", "§7Claim rewards and check today's mission.", [
				"Claim daily coins" => "/daily", "View daily mission" => "/mission", "Open a crate" => "/crate"
			]),
			default => null
		};
		if($form !== null){
			$player->sendForm($form);
			return;
		}
		$quickCommands = [3 => "/arena", 4 => "/stats", 5 => "/spawn"];
		$this->plugin->getServer()->dispatchCommand($player, substr($quickCommands[$data], 1));
	}
}
