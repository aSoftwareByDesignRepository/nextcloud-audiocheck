<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Migration;

use OCA\AudioCheck\Migration\AudioCheckTableCatalog;
use OCA\AudioCheck\Repair\SchemaTableCatalog;
use OCA\AudioCheck\Repair\UninstallDropTables;
use OCA\AudioCheck\Service\UpgradeBackupCatalog;
use PHPUnit\Framework\TestCase;

/**
 * The three table lists and the migrations must never drift apart (SPEC BE-11).
 * A table created by a migration but absent from the uninstall list would
 * survive an app removal; one absent from the backup list would be lost on
 * restore.
 */
final class MigrationCatalogConsistencyTest extends TestCase
{
	private function root(): string
	{
		return dirname(__DIR__, 3);
	}

	/** @return list<string> */
	private function createdTables(): array
	{
		$created = [];
		foreach (glob($this->root() . '/lib/Migration/Version*.php') ?: [] as $file) {
			$source = (string)file_get_contents($file);
			preg_match_all('/createTable\(\s*\'([^\']+)\'/', $source, $matches);
			$created = array_merge($created, $matches[1]);
		}
		$created = array_values(array_unique($created));
		sort($created);
		return $created;
	}

	public function testEveryCreatedTableIsCatalogued(): void
	{
		$created = $this->createdTables();
		$catalog = AudioCheckTableCatalog::TABLES;
		sort($catalog);
		self::assertSame($created, $catalog);
	}

	public function testEveryCreatedTableIsDroppedOnUninstallAndBackedUpBeforeUpdate(): void
	{
		$created = $this->createdTables();
		$uninstall = UninstallDropTables::TABLES;
		sort($uninstall);
		self::assertSame($created, $uninstall, 'UninstallDropTables must list every table ever created.');

		$backup = UpgradeBackupCatalog::BACKUP_TABLES;
		sort($backup);
		self::assertSame($uninstall, $backup, 'UpgradeBackupCatalog must match the uninstall list.');
	}

	public function testExpectedTablesAreCreatedMinusDroppedLegacy(): void
	{
		$expected = array_values(array_diff($this->createdTables(), SchemaTableCatalog::DROPPED_LEGACY_TABLES));
		$catalog = SchemaTableCatalog::EXPECTED_TABLES;
		sort($catalog);
		self::assertSame($expected, $catalog);
	}

	public function testMigrationsAreSequentialAfter1009(): void
	{
		$names = array_map('basename', glob($this->root() . '/lib/Migration/Version*.php') ?: []);
		sort($names);
		self::assertContains('Version1010Date20261220100000.php', $names);
		self::assertContains('Version1011Date20261220110000.php', $names);
		self::assertContains('Version1012Date20261220120000.php', $names);
		self::assertContains('Version1013Date20261221120000.php', $names);
	}
}
