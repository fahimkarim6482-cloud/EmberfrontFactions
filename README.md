# Emberfront Factions SMP

A Bedrock focused Factions SMP plugin for PocketMine-MP 5. It adds persistent factions, protected claims, PvP tracking, coins, daily rewards, basic shop commands, staff tools, and player stats.

## Requirements

- PocketMine-MP 5 with the SQLite3 PHP extension available.
- A world configured and loaded by PocketMine-MP.
- Bedrock clients connect through PocketMine-MP's normal Bedrock server support.

## Install

1. Copy this plugin folder into the server's `plugins` folder when using DevTools, or package `plugin.yml`, `resources/config.yml`, and `src/` into a `.phar` with a PocketMine-MP compatible plugin packager.
2. Start the server once to create `plugin_data/EmberfrontFactions/config.yml` and its SQLite database.
3. In game, use `/setspawn` to save the lobby location and `/setarena` to save the arena destination. Players can open the Bedrock menu with `/menu`; the faction hub includes a guided create form.
4. Add staff ranks with `/setrank <online-player> helper|moderator|admin|owner`.

## Commands

- Factions: `/f create [name]` (opens a Bedrock form when the name is omitted), `/f invite [online-player]` (opens a player picker when omitted), `/f accept`, `/f kick`, `/f leave`, `/f disband`, `/f promote`, `/f leader`, `/f claim`, `/f unclaim`, `/f unclaimall`, `/f sethome`, `/f home`, `/f map` (show nearby claims), `/f chat` (toggle faction-only chat), `/f ally`, `/f enemy`, `/f neutral`, `/f info [faction]` (shows your own faction when omitted), `/f top`.
- Travel: `/spawn`, `/setspawn`, `/arena` (Bedrock arena info and enter form), `/setarena`.
- Economy and profile: `/balance`, `/pay`, `/daily`, `/shop` (Bedrock buy and sell menu), `/buy bread|iron_ingot|gold_ingot [count]`, `/sell` while holding a supported crop or ingot, `/ah` (Bedrock browse and buy form, including a My Listings button), `/ah own` (view and cancel your listings in a Bedrock form), `/ah sell [price]` (opens a Bedrock price form when omitted), `/ah buy <id>`, `/ah cancel <id>`, `/baltop`, `/killtop`, `/stats` (Bedrock player profile with rank coin bonus), `/stats <online-player>`.
- Seasons: `/season top`; staff with `emberfront.admin.season` can start a fresh season with `/season reset <new name>`. This resets seasonal PvP stats while keeping lifetime stats.
- Progress and rewards: `/mission` opens the Bedrock mission progress and claim form, `/mission claim` claims by command, `/crate`.
- Staff: `/setrank`, `/keygive <online-player> [count]`, `/ban`, `/unban`, `/mute`, `/unmute`, `/warn`, `/kick`, `/freeze`, `/unfreeze`, `/stafflogs [1-20]`, `/announce`.
- Help: `/menu`, `/f help`.

## Setup and safety

- Permissions are declared in `plugin.yml`; server operators can assign individual permissions through a permissions plugin.
- Faction claims protect block breaking, placement, interaction, bucket use, fire spread, and explosion damage. Claims are stored by world and chunk.
- PvP kill streaks award configurable coin bonuses at 5, 10, and 25 kills; change `pvp.killstreak-rewards` in the config.
- Combat tags block `/spawn`, `/arena join` and `/f home` until the tag expires; logging out during a tag records a death and power loss.
- Season name is configurable under `season.name`; staff can reset seasonal stats with `/season reset <new name>`.
- Staff actions and faction create/disband events are written to the SQLite audit log. Operators can review recent entries with `/stafflogs`.
- Configure the sidebar, economy, daily reward, mission target, safe spawn radius, knockback, rank prefixes/colors/coin multipliers/permissions and announcement text in `resources/config.yml` before first start. Configured rank coin multipliers apply to this plugin's daily, mission, PvP, crate, mob, farming and Auction House seller rewards.
- Back up `plugin_data/EmberfrontFactions/emberfront.sqlite3` before server upgrades.

## Current scope

This is a self-contained starting gameplay plugin, not a complete network package. `/menu` uses Bedrock's native form UI, and the sidebar shows player rank, faction, coins, lifetime kills, season kills, deaths, power and online count. The Auction House has Bedrock browse, buy, own-listing, cancel, and item-price forms. Crates have a Bedrock reward preview and open button. `/arena` opens a Bedrock arena info and enter form; the arena remains a single configured teleport point without matchmaking or queues. Seasonal PvP rankings are included and reset manually by staff. It does not include a maintained anti-cheat or NPC game selectors. Use separately maintained plugins that explicitly support your exact PocketMine-MP release for those systems. Ranks use configured prefixes, chat colors, permissions and coin reward multipliers; the plugin does not include a web store or purchase verification.

PocketMine-MP plugins run on the server main thread; this plugin uses SQLite for a small server and is not benchmarked for large networks. Take backups and verify compatibility on a staging server before using it for a live season.
