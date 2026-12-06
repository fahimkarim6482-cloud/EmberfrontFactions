<?php

declare(strict_types=1);

namespace Emberfront\Factions;

use SQLite3;
use SQLite3Result;
use SQLite3Stmt;

final class Database{
	private SQLite3 $connection;

	public function __construct(string $file){
		$this->connection = new SQLite3($file);
		$this->connection->busyTimeout(5000);
		$this->connection->exec("PRAGMA journal_mode = WAL");
		$this->connection->exec("PRAGMA foreign_keys = ON");
		$this->connection->exec("PRAGMA synchronous = NORMAL");
		$this->installSchema();
	}

	private function installSchema() : void{
		$schema = [
			"CREATE TABLE IF NOT EXISTS players (
				uuid TEXT PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE,
				coins INTEGER NOT NULL DEFAULT 0, kills INTEGER NOT NULL DEFAULT 0,
				deaths INTEGER NOT NULL DEFAULT 0, streak INTEGER NOT NULL DEFAULT 0,
				best_streak INTEGER NOT NULL DEFAULT 0, power REAL NOT NULL DEFAULT 10,
				rank TEXT NOT NULL DEFAULT 'member', last_daily TEXT NOT NULL DEFAULT '',
				mission_date TEXT NOT NULL DEFAULT '', mission_kills INTEGER NOT NULL DEFAULT 0,
				mission_claimed INTEGER NOT NULL DEFAULT 0, crate_keys INTEGER NOT NULL DEFAULT 0,
				last_power_day TEXT NOT NULL DEFAULT '',
				updated_at INTEGER NOT NULL DEFAULT 0
			)",
			"CREATE TABLE IF NOT EXISTS factions (
				id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL COLLATE NOCASE UNIQUE,
				leader_uuid TEXT NOT NULL, description TEXT NOT NULL DEFAULT '',
				home_world TEXT NOT NULL DEFAULT '', home_x REAL, home_y REAL, home_z REAL,
				created_at INTEGER NOT NULL
			)",
			"CREATE TABLE IF NOT EXISTS faction_members (
				uuid TEXT PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE,
				faction_id INTEGER NOT NULL, rank TEXT NOT NULL DEFAULT 'Member', joined_at INTEGER NOT NULL,
				FOREIGN KEY(faction_id) REFERENCES factions(id) ON DELETE CASCADE
			)",
			"CREATE INDEX IF NOT EXISTS faction_members_faction ON faction_members(faction_id)",
			"CREATE TABLE IF NOT EXISTS faction_invites (
				uuid TEXT PRIMARY KEY, faction_id INTEGER NOT NULL, inviter_uuid TEXT NOT NULL,
				expires_at INTEGER NOT NULL, FOREIGN KEY(faction_id) REFERENCES factions(id) ON DELETE CASCADE
			)",
			"CREATE TABLE IF NOT EXISTS claims (
				world TEXT NOT NULL, chunk_x INTEGER NOT NULL, chunk_z INTEGER NOT NULL,
				faction_id INTEGER NOT NULL, claimed_at INTEGER NOT NULL,
				PRIMARY KEY(world, chunk_x, chunk_z), FOREIGN KEY(faction_id) REFERENCES factions(id) ON DELETE CASCADE
			)",
			"CREATE INDEX IF NOT EXISTS claims_faction ON claims(faction_id)",
			"CREATE TABLE IF NOT EXISTS relations (
				faction_id INTEGER NOT NULL, other_id INTEGER NOT NULL, relation TEXT NOT NULL,
				PRIMARY KEY(faction_id, other_id), FOREIGN KEY(faction_id) REFERENCES factions(id) ON DELETE CASCADE,
				FOREIGN KEY(other_id) REFERENCES factions(id) ON DELETE CASCADE
			)",
			"CREATE TABLE IF NOT EXISTS auctions (
				id INTEGER PRIMARY KEY AUTOINCREMENT, seller_uuid TEXT NOT NULL, seller_name TEXT NOT NULL,
				item_nbt TEXT NOT NULL, item_name TEXT NOT NULL, item_count INTEGER NOT NULL,
				price INTEGER NOT NULL, created_at INTEGER NOT NULL
			)",
			"CREATE INDEX IF NOT EXISTS auctions_created ON auctions(created_at)",
			"CREATE TABLE IF NOT EXISTS punishments (
				name TEXT NOT NULL COLLATE NOCASE, kind TEXT NOT NULL, expires_at INTEGER NOT NULL DEFAULT 0,
				reason TEXT NOT NULL, staff_name TEXT NOT NULL, created_at INTEGER NOT NULL,
				PRIMARY KEY(name, kind)
			)",
			"CREATE TABLE IF NOT EXISTS warnings (
				id INTEGER PRIMARY KEY AUTOINCREMENT, target_name TEXT NOT NULL COLLATE NOCASE,
				reason TEXT NOT NULL, staff_name TEXT NOT NULL, created_at INTEGER NOT NULL
			)",
			"CREATE TABLE IF NOT EXISTS audit_log (
				id INTEGER PRIMARY KEY AUTOINCREMENT, actor TEXT NOT NULL, action TEXT NOT NULL,
				details TEXT NOT NULL, created_at INTEGER NOT NULL
			)"
		];
		foreach($schema as $sql){
			$this->connection->exec($sql);
		}
		$playerColumns = array_column($this->all("PRAGMA table_info(players)"), "name");
		foreach(["season_kills", "season_deaths"] as $column){
			if(!in_array($column, $playerColumns, true)){
				$this->connection->exec("ALTER TABLE players ADD COLUMN {$column} INTEGER NOT NULL DEFAULT 0");
			}
		}
	}

	/** @param array<int, mixed> $parameters */
	public function execute(string $sql, array $parameters = []) : int{
		$statement = $this->prepare($sql, $parameters);
		$result = $statement->execute();
		if($result instanceof SQLite3Result){
			$result->finalize();
		}
		$statement->close();
		return $this->connection->changes();
	}

	/** @param array<int, mixed> $parameters
	 *  @return array<string, mixed>|null
	 */
	public function one(string $sql, array $parameters = []) : ?array{
		$statement = $this->prepare($sql, $parameters);
		$result = $statement->execute();
		$row = $result instanceof SQLite3Result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		if($result instanceof SQLite3Result){
			$result->finalize();
		}
		$statement->close();
		return $row === false ? null : $row;
	}

	/** @param array<int, mixed> $parameters
	 *  @return array<int, array<string, mixed>>
	 */
	public function all(string $sql, array $parameters = []) : array{
		$statement = $this->prepare($sql, $parameters);
		$result = $statement->execute();
		$rows = [];
		if($result instanceof SQLite3Result){
			while(($row = $result->fetchArray(SQLITE3_ASSOC)) !== false){
				$rows[] = $row;
			}
			$result->finalize();
		}
		$statement->close();
		return $rows;
	}

	public function lastInsertId() : int{
		return $this->connection->lastInsertRowID();
	}

	public function close() : void{
		$this->connection->close();
	}

	/** @param array<int, mixed> $parameters */
	private function prepare(string $sql, array $parameters) : SQLite3Stmt{
		$statement = $this->connection->prepare($sql);
		foreach(array_values($parameters) as $index => $value){
			$type = match(true){
				is_int($value), is_bool($value) => SQLITE3_INTEGER,
				is_float($value) => SQLITE3_FLOAT,
				$value === null => SQLITE3_NULL,
				default => SQLITE3_TEXT
			};
			$statement->bindValue($index + 1, is_bool($value) ? (int) $value : $value, $type);
		}
		return $statement;
	}
}
