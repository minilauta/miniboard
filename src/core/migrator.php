<?php

namespace minichan\core;

use Exception;

require_once __DIR__ . '/db_migration.php';

class Migrator
{
	/**
	 * Summary of connection
	 * @var DbConnection
	 */
	private DbConnection $connection;

	/**
	 * Summary of migrations
	 * @var DbMigration[]
	 */
	private array $migrations;

	public function __construct(DbConnection $connection)
	{
		$this->connection = $connection;

		$scan = scandir(DB_MIGRATION_DIR, SCANDIR_SORT_ASCENDING);
		if ($scan === false) {
			throw new Exception('DB_MIGRATION_DIR not found or not readable');
		}

		$files = array_filter(array_slice($scan, 2), function (string $file) {
			return str_ends_with($file, '.yaml') || str_ends_with($file, '.yml');
		});

		$this->migrations = [];
		foreach ($files as $file) {
			$this->migrations[] = new DbMigration(basename($file));
		}
	}

	public function init(): bool|int
	{
		return $this->connection->get_pdo()->exec('
			CREATE TABLE IF NOT EXISTS migration (
				`filename` varchar(256) NOT NULL,
				`version` int NOT NULL,
				`script` text NOT NULL,
				PRIMARY KEY(`filename`),
				UNIQUE KEY (`version`)
			) ENGINE=InnoDB
			CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
		');
	}

	public function insert(\PDO $pdo, DbMigration $migration): bool
	{
		$sth = $pdo->prepare('
			INSERT INTO migration (
				filename,
				version,
				script
			)
			VALUES (
				:filename,
				:version,
				:script
			)
		');
		return $sth->execute([
			'filename' => $migration->get_filename(),
			'version' => $migration->get_version(),
			'script' => $migration->get_script(),
		]);
	}

	/**
	 * Runs the migrations newer than the current db version, returns the number of migrations run.
	 */
	public function migrate(): int
	{
		$sth = $this->connection->get_pdo()
			->query('SELECT filename, version, script FROM migration ORDER BY version DESC LIMIT 1');
		if (empty($current = $sth->fetch())) {
			$current = [
				'version' => -1,
				'filename' => 'NULL',
			];
		}

		printf("migrator: current db version: v%s:%s\n", $current['version'], $current['filename']);
		$migrated_n = 0;
		foreach ($this->migrations as $migration) {
			if ($migration->get_version() <= $current['version']) {
				printf("migrator: skipping migration v%s:%s\n", $migration->get_version(), $migration->get_filename());
				continue;
			}

			$this->connection->get_pdo()->exec($migration->get_script()); // NOTE: MySQL/MariaDB implicitly commits DDL
			$this->connection->transaction(function(\PDO $pdo) use ($migration) {
				$this->insert($pdo, $migration);
			});
			printf("migrator: migrated db to: v%s:%s\n", $migration->get_version(), $migration->get_filename());
			$migrated_n++;
		}

		return $migrated_n;
	}
}
