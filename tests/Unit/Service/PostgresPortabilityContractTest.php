<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * BE-15 portability contract (matrix fix wave): the pre-fix ±1 s merge used
 * MySQL backticks and broke PostgreSQL — the app declares mysql+pgsql, so
 * every SQL fragment in the bookmarks module must be ANSI-portable.
 *
 * Static scan: no backticks, no MySQL-only constructs; the merge query must
 * use bound range predicates (position_ms >= N AND <= N) and IS NULL
 * predicates for fingerprint/deleted_at.
 */
final class PostgresPortabilityContractTest extends TestCase
{
	/** @return list<string> */
	private static function moduleFiles(): array
	{
		$root = dirname(__DIR__, 3) . '/lib';
		return [
			$root . '/Service/BookmarkService.php',
			$root . '/Controller/BookmarkApiTrait.php',
			$root . '/BackgroundJob/BookmarkIdentityRepairJob.php',
		];
	}

	/**
	 * Source minus comments — docblock code-spans (`ac_bookmarks`) are prose,
	 * not SQL; only executable code is scanned.
	 */
	private static function codeOnly(string $source): string
	{
		$source = preg_replace('#/\*\*.*?\*/#s', '', $source) ?? $source;
		$source = preg_replace('#/\*.*?\*/#s', '', $source) ?? $source;
		$source = preg_replace('#//[^\n]*#', '', $source) ?? $source;
		return $source;
	}

	private static function combinedSource(): string
	{
		$source = '';
		foreach (self::moduleFiles() as $file) {
			$content = file_get_contents($file);
			self::assertIsString($content, $file . ' must exist');
			$source .= self::codeOnly($content) . "\n";
		}
		return $source;
	}

	public function testNoBackticksInModuleSql(): void
	{
		foreach (self::moduleFiles() as $file) {
			$source = file_get_contents($file);
			self::assertIsString($source);
			self::assertStringNotContainsString(
				'`',
				self::codeOnly($source),
				basename($file) . ' must not use MySQL backtick quoting — PostgreSQL rejects it',
			);
		}
	}

	public function testNoMysqlOnlyConstructs(): void
	{
		$source = self::combinedSource();
		foreach (
			[
				'ON DUPLICATE KEY',
				'INSERT IGNORE',
				'REPLACE INTO',
				'UNIX_TIMESTAMP',
				'IFNULL(',
				'LAST_INSERT_ID',
				'GROUP_CONCAT',
				'DATE_FORMAT(',
			] as $construct
		) {
			self::assertStringNotContainsStringIgnoringCase(
				$construct,
				$source,
				"MySQL-only construct '$construct' must not appear in the bookmarks module",
			);
		}
	}

	public function testMergeUsesPortableRangePredicates(): void
	{
		$raw = file_get_contents(dirname(__DIR__, 3) . '/lib/Service/BookmarkService.php');
		self::assertIsString($raw);
		$source = self::codeOnly($raw);
		// The ±1 s merge must be expressed as bound >= / <= predicates.
		self::assertMatchesRegularExpression(
			'/gte\(\s*[\'"]position_ms[\'"]/',
			$source,
			'merge window lower bound must be a bound parameter (position_ms >= ?)',
		);
		self::assertMatchesRegularExpression(
			'/lte\(\s*[\'"]position_ms[\'"]/',
			$source,
			'merge window upper bound must be a bound parameter (position_ms <= ?)',
		);
		// No BETWEEN or ABS() or BETWEEN-style arithmetic SQL either — range
		// predicates stay driver-agnostic.
		self::assertDoesNotMatchRegularExpression('/\bBETWEEN\b/', $source);
		self::assertDoesNotMatchRegularExpression('/ABS\s*\(/', $source);
	}

	public function testIdentityAndTombstonePredicatesUseIsNull(): void
	{
		$raw = file_get_contents(dirname(__DIR__, 3) . '/lib/Service/BookmarkService.php');
		self::assertIsString($raw);
		$source = self::codeOnly($raw);
		self::assertStringContainsString("isNull('deleted_at')", $source);
		self::assertStringContainsString("isNull('fingerprint')", $source);
		self::assertStringContainsString("isNull('file_id')", $source);
		self::assertStringContainsString("isNotNull('file_id')", $source);
		self::assertStringContainsString("isNotNull('fingerprint')", $source);
	}

	public function testNoRawQueryStrings(): void
	{
		// All access must go through the bound-parameter query builder.
		$source = self::combinedSource();
		self::assertDoesNotMatchRegularExpression(
			'/\$this->db->(prepare|query|executeQuery|executeStatement|executeUpdate)\(/',
			$source,
			'raw statements are forbidden — use the query builder with bound parameters',
		);
	}
}
