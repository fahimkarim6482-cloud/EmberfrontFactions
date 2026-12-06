<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use pocketmine\entity\Entity;
use pocketmine\event\Listener;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockBurnEvent;
use pocketmine\event\block\BlockExplodeEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDeathEvent;
use pocketmine\event\entity\EntityExplodeEvent;
use pocketmine\event\player\PlayerChatEvent;
use pocketmine\event\player\PlayerBucketEmptyEvent;
use pocketmine\event\player\PlayerBucketFillEvent;
use pocketmine\event\player\PlayerDeathEvent;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\event\player\PlayerPreLoginEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\player\Player;
use pocketmine\player\chat\LegacyRawChatFormatter;
use pocketmine\world\Position;
use pocketmine\utils\TextFormat;

final class ServerListener implements Listener{
	public function __construct(private Main $plugin){}

	public function onPreLogin(PlayerPreLoginEvent $event) : void{
		$name = strtolower($event->getPlayerInfo()->getUsername());
		$ban = $this->plugin->db()->one("SELECT * FROM punishments WHERE name = ? AND kind = 'ban'", [$name]);
		if($ban === null){
			return;
		}
		if((int) $ban["expires_at"] > 0 && (int) $ban["expires_at"] <= time()){
			$this->plugin->db()->execute("DELETE FROM punishments WHERE name = ? AND kind = 'ban'", [$name]);
			return;
		}
		$reason = $ban["reason"] !== "" ? $ban["reason"] : "No reason provided";
		$event->setKickFlag(PlayerPreLoginEvent::KICK_FLAG_PLUGIN, "You are banned. Reason: {$reason}");
	}

	public function onJoin(PlayerJoinEvent $event) : void{
		$player = $event->getPlayer();
		$this->plugin->touchPlayer($player);
		$this->plugin->applyRank($player);
		$this->plugin->scoreboard()->show($player);
		$event->setJoinMessage("§8[§a+§8] " . $this->plugin->rankPrefix($player) . " §f" . $player->getName());
		$player->sendMessage("§8§m--------------------------------");
		$player->sendMessage("§6Welcome to §f" . $this->plugin->getConfig()->get("server-name", "EMBERFRONT") . " §6Factions SMP");
		$player->sendMessage("§7Type §f/menu §7for the command menu. §8| §7Daily reward: §f/daily");
		$player->sendMessage("§8§m--------------------------------");
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$player = $event->getPlayer();
		$this->plugin->handleQuit($player);
		$this->plugin->scoreboard()->remove($player);
		$this->plugin->removeRank($player);
		$event->setQuitMessage("§8[§c-§8] " . $this->plugin->rankPrefix($player) . " §f" . $player->getName());
	}

	public function onChat(PlayerChatEvent $event) : void{
		$player = $event->getPlayer();
		$mute = $this->plugin->db()->one("SELECT expires_at, reason FROM punishments WHERE name = ? AND kind = 'mute'", [strtolower($player->getName())]);
		if($mute !== null){
			if((int) $mute["expires_at"] === 0 || (int) $mute["expires_at"] > time()){
				$event->cancel();
				$player->sendMessage("§cYou are muted. Reason: " . $mute["reason"]);
				return;
			}
			$this->plugin->db()->execute("DELETE FROM punishments WHERE name = ? AND kind = 'mute'", [strtolower($player->getName())]);
		}
		if($this->plugin->isFactionChatEnabled($player)){
			$event->cancel();
			$this->plugin->sendFactionChat($player, $event->getMessage());
			return;
		}
		$member = $this->plugin->factions()->member($player->getUniqueId()->toString());
		$faction = $member !== null ? "§6[" . $member["faction_name"] . "] " : "";
		$prefix = $this->plugin->rankPrefix($player);
		$color = $this->plugin->rankColor($player);
		$event->setChatFormatter(new LegacyRawChatFormatter($faction . $prefix . " §f{%0} §8» " . $color . "{%1}"));
	}

	public function onMove(PlayerMoveEvent $event) : void{
		$player = $event->getPlayer();
		if(!$this->plugin->isFrozen($player)){
			return;
		}
		$from = $event->getFrom();
		$to = $event->getTo();
		if($from->getFloorX() !== $to->getFloorX() || $from->getFloorY() !== $to->getFloorY() || $from->getFloorZ() !== $to->getFloorZ()){
			$event->cancel();
		}
	}

	public function onDamage(EntityDamageByEntityEvent $event) : void{
		$victim = $event->getEntity();
		$attacker = $this->findPlayerDamager($event->getDamager());
		if(!$victim instanceof Player || $attacker === null){
			return;
		}
		if(!$this->plugin->isPvpAllowed($victim) || !$this->plugin->isPvpAllowed($attacker)){
			$event->cancel();
			return;
		}
		if($this->plugin->factions()->isFriendly($victim->getUniqueId()->toString(), $attacker->getUniqueId()->toString())){
			$event->cancel();
			$attacker->sendMessage("§cFriendly fire is disabled for faction members and allies.");
			return;
		}
		$force = max(0.1, min(1.0, (float) $this->plugin->getConfig()->getNested("pvp.knockback-force", 0.42)));
		$verticalLimit = max(0.1, min(1.2, (float) $this->plugin->getConfig()->getNested("pvp.vertical-knockback-limit", 0.4)));
		$event->setKnockBack($force);
		$event->setVerticalKnockBackLimit($verticalLimit);
		$this->plugin->tagCombat($victim, $attacker);
	}

	public function onPlayerDeath(PlayerDeathEvent $event) : void{
		$this->plugin->recordPlayerDeath($event->getPlayer());
	}

	public function onMobDeath(EntityDeathEvent $event) : void{
		$entity = $event->getEntity();
		if($entity instanceof Player){
			return;
		}
		$lastDamage = $entity->getLastDamageCause();
		if($lastDamage instanceof EntityDamageByEntityEvent){
			$attacker = $this->findPlayerDamager($lastDamage->getDamager());
			if($attacker !== null){
				$this->plugin->rewardMobKill($attacker);
			}
		}
	}

	public function onBreak(BlockBreakEvent $event) : void{
		$player = $event->getPlayer();
		if(!$this->plugin->canEditAt($player, $event->getBlock()->getPosition())){
			$event->cancel();
			$player->sendMessage("§cThis land is protected by a faction.");
			return;
		}
		if(!$event->isCancelled()){
			$this->plugin->rewardFarmingDrops($player, $event->getDrops());
		}
	}

	public function onPlace(BlockPlaceEvent $event) : void{
		$player = $event->getPlayer();
		foreach($event->getTransaction()->getBlocks() as [$x, $y, $z, $block]){
			if(!$this->plugin->canEditAt($player, $block->getPosition())){
				$event->cancel();
				$player->sendMessage("§cThis land is protected by a faction.");
				return;
			}
		}
	}

	public function onInteract(PlayerInteractEvent $event) : void{
		if(!$this->plugin->canEditAt($event->getPlayer(), $event->getBlock()->getPosition())){
			$event->cancel();
			$event->getPlayer()->sendMessage("§cThis land is protected by a faction.");
		}
	}

	public function onBucketEmpty(PlayerBucketEmptyEvent $event) : void{
		$player = $event->getPlayer();
		$clicked = $event->getBlockClicked();
		$target = $clicked->getSide($event->getBlockFace());
		if(!$this->plugin->canEditAt($player, $clicked->getPosition()) || !$this->plugin->canEditAt($player, $target->getPosition())){
			$event->cancel();
			$player->sendMessage("§cThis land is protected by a faction.");
		}
	}

	public function onBucketFill(PlayerBucketFillEvent $event) : void{
		$player = $event->getPlayer();
		if(!$this->plugin->canEditAt($player, $event->getBlockClicked()->getPosition())){
			$event->cancel();
			$player->sendMessage("§cThis land is protected by a faction.");
		}
	}

	public function onBlockBurn(BlockBurnEvent $event) : void{
		if($this->isClaimed($event->getBlock()->getPosition())){
			$event->cancel();
		}
	}

	public function onEntityExplode(EntityExplodeEvent $event) : void{
		$event->setBlockList(array_values(array_filter($event->getBlockList(), fn($block) => !$this->isClaimed($block->getPosition()))));
		$event->setIgnitions(array_values(array_filter($event->getIgnitions(), fn($block) => !$this->isClaimed($block->getPosition()))));
	}

	public function onBlockExplode(BlockExplodeEvent $event) : void{
		$event->setAffectedBlocks(array_values(array_filter($event->getAffectedBlocks(), fn($block) => !$this->isClaimed($block->getPosition()))));
		$event->setIgnitions(array_values(array_filter($event->getIgnitions(), fn($block) => !$this->isClaimed($block->getPosition()))));
	}

	private function isClaimed(Position $position) : bool{
		return $this->plugin->factions()->claimOwner($position->getWorld()->getFolderName(), $position->getFloorX(), $position->getFloorZ()) !== null;
	}

	private function findPlayerDamager(Entity $entity) : ?Player{
		if($entity instanceof Player){
			return $entity;
		}
		if(method_exists($entity, "getOwningEntity")){
			$owner = $entity->getOwningEntity();
			return $owner instanceof Player ? $owner : null;
		}
		return null;
	}
}
