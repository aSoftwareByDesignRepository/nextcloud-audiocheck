<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Service\ContinuityService;
use PHPUnit\Framework\TestCase;

/**
 * BE-08 security contract for ContinuityService (source-level invariants):
 * bound SQL only, atomic batches, opt-in gate on writes, disjoint bookmark
 * identity, retention bounds, no user content in logs.
 */
final class ContinuityServiceContractTest extends TestCase
{
	private function source(): string
	{
		$source = file_get_contents(dirname(__DIR__, 3) . '/lib/Service/ContinuityService.php');
		$this->assertIsString($source);
		return $source;
	}

	public function testAllWritesAreTransactionalAndPerUserLocked(): void
	{
		$source = $this->source();
		$this->assertStringContainsString('beginTransaction', $source);
		$this->assertStringContainsString('rollBack', $source);
		$this->assertStringContainsString('commit', $source);
		$this->assertStringContainsString('ILockingProvider::LOCK_EXCLUSIVE', $source);
	}

	public function testOnlyBoundParametersReachTheDatabase(): void
	{
		$source = $this->source();
		$this->assertStringContainsString('createNamedParameter', $source);
		// No variable interpolation into SQL text.
		$this->assertDoesNotMatchRegularExpression('/(query|executeQuery|executeStatement)\s*\(\s*["\'][^"\']*\$/', $source);
	}

	public function testWritesAreGatedOnTheOptIn(): void
	{
		$source = $this->source();
		$this->assertStringContainsString('wantsContinuity', $source);
		foreach (['syncProgress', 'syncPlaylists', 'syncBookmarks', 'deletePlaylist'] as $method) {
			$this->assertMatchesRegularExpression(
				'/function ' . $method . '\([^)]*\)[^{]*\{[^}]*requireEnabled\(\$userId\)/s',
				$source,
				$method . ' must require the opt-in',
			);
		}
		// Erasure must NOT be gated — it is the opt-out path itself.
		$this->assertDoesNotMatchRegularExpression(
			'/function deleteAll\([^)]*\)[^{]*\{[^}]*requireEnabled/s',
			$source,
		);
	}

	public function testContinuityOnlyTouchesFingerprintBookmarkRows(): void
	{
		$source = $this->source();
		// Every ac_bookmarks access carries the disjoint-identity predicates.
		$this->assertMatchesRegularExpression('/ac_bookmarks.*isNull\(\'file_id\'\)/s', $source);
		$this->assertMatchesRegularExpression('/ac_bookmarks.*isNotNull\(\'fingerprint\'\)/s', $source);
		// The update path re-asserts file_id IS NULL — defense in depth.
		$this->assertMatchesRegularExpression('/update\(\'ac_bookmarks\'\).*isNull\(\'file_id\'\)/s', $source);
	}

	public function testRetentionIsBoundedToNinetyDays(): void
	{
		$source = $this->source();
		$this->assertStringContainsString('TOMBSTONE_TTL_MS = 90 * 24 * 3600 * 1000', $source);
		$this->assertMatchesRegularExpression('/function purgeExpiredTombstones/', $source);
	}

	public function testCapsMatchTheSpec(): void
	{
		$this->assertSame(20_000, ContinuityService::MAX_PROGRESS_ROWS);
		$this->assertSame(10_000, ContinuityService::MAX_BOOKMARK_ROWS);
		$this->assertSame(200, ContinuityService::MAX_PLAYLIST_ROWS);
		$this->assertSame(10_000, ContinuityService::MAX_PLAYLIST_ITEMS);
		$this->assertSame(2 * 1024 * 1024, ContinuityService::MAX_METADATA_BYTES);
		$this->assertSame(1024 * 1024, ContinuityService::MAX_REQUEST_BYTES);
		$this->assertSame(500, ContinuityService::MAX_PROGRESS_BATCH);
		$this->assertSame(100, ContinuityService::MAX_PLAYLIST_BATCH);
		$this->assertSame(500, ContinuityService::MAX_BOOKMARK_BATCH);
	}

	public function testNoLoggingOfUserContent(): void
	{
		// TH-12: playlist names, notes, fingerprints never hit logs — the
		// service takes no logger at all, which makes leaks structurally
		// impossible.
		$source = $this->source();
		$this->assertStringNotContainsString('logger', $source);
	}

	public function testErasureCoversAllContinuityTables(): void
	{
		$source = $this->source();
		foreach (['ac_continuity_playlists', 'ac_continuity_progress', 'ac_bookmarks', 'ac_continuity_playlist_items'] as $table) {
			$this->assertStringContainsString($table, $source, $table);
		}
		$this->assertStringContainsString('public function purgeUser(string $userId): void', $source);
	}

	public function testWireRowsNeverLeakServerColumns(): void
	{
		$source = $this->source();
		// The serializers are explicit field lists — no user_id, no raw `id`.
		$this->assertMatchesRegularExpression('/function progressRowOut.*\'fingerprint\'.*\'serverUpdatedAt\'/s', $source);
		$this->assertMatchesRegularExpression('/function playlistRowOut.*\'itemFingerprints\'.*\'serverUpdatedAt\'/s', $source);
		// Each serializer body (bounded by the next method) must stay a pure
		// allowlist — no user_id, no internal columns.
		preg_match_all('/function \w+RowOut\(.*?\n\t\}/s', $source, $matches);
		$this->assertSame(3, count($matches[0]));
		foreach ($matches[0] as $fn) {
			$this->assertStringNotContainsString('user_id', $fn);
		}
	}
}
