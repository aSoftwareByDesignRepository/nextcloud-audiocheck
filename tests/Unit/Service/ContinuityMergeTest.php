<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Service\ContinuityMerge;
use PHPUnit\Framework\TestCase;

/**
 * IN-01 merge + allowlist contract (pure, DB-free):
 * LWW by client_updated_at, tie→server, skew→server (new rows clamped),
 * tombstones as high-water marks, strict allowlist validation.
 * Mirrors mobile/src/continuity/{merge,payload}.ts semantics.
 */
final class ContinuityMergeTest extends TestCase
{
	private const NOW = 1_700_000_000_000;

	private static function fp(string $suffix): string
	{
		return str_pad(strtolower($suffix), 64, 'a', STR_PAD_LEFT);
	}

	/** @return array<string, mixed> */
	private static function progressRow(string $fp, int $positionMs, int $updatedAt): array
	{
		return [
			'fingerprint' => $fp,
			'positionMs' => $positionMs,
			'durationMs' => 600_000,
			'playbackSpeed' => 100,
			'finished' => false,
			'updatedAt' => $updatedAt,
		];
	}

	/** @return array<string, mixed> */
	private static function storedProgress(array $row, int $id = 1, int $serverUpdatedAt = 9_999): array
	{
		return $row + ['id' => $id, 'deletedAt' => null, 'serverUpdatedAt' => $serverUpdatedAt];
	}

	// ── Progress LWW ────────────────────────────────────────────────────

	public function testNewerClientWins(): void
	{
		$existing = ['f1' => self::storedProgress(self::progressRow('f1', 100, 1000))];
		$plan = ContinuityMerge::planProgress($existing, [self::progressRow('f1', 200, 2000)], self::NOW);
		self::assertTrue($plan[0]['write']);
		self::assertFalse($plan[0]['conflict']);
		self::assertSame(200, $plan[0]['row']['positionMs']);
	}

	public function testOlderClientNeverOverwritesNewer(): void
	{
		// IN-01-AC-3: out-of-order updates — the older stamp loses.
		$existing = ['f1' => self::storedProgress(self::progressRow('f1', 200, 2000))];
		$plan = ContinuityMerge::planProgress($existing, [self::progressRow('f1', 100, 1000)], self::NOW);
		self::assertFalse($plan[0]['write']);
		self::assertTrue($plan[0]['conflict']);
		self::assertSame(2000, $plan[0]['row']['updatedAt']);
	}

	public function testTieKeepsServerCopy(): void
	{
		$existing = ['f1' => self::storedProgress(self::progressRow('f1', 200, 1000))];
		$plan = ContinuityMerge::planProgress($existing, [self::progressRow('f1', 100, 1000)], self::NOW);
		self::assertFalse($plan[0]['write']);
		self::assertTrue($plan[0]['conflict'], 'differing tie is a conflict');
	}

	public function testTieWithIdenticalContentIsNoConflict(): void
	{
		$existing = ['f1' => self::storedProgress(self::progressRow('f1', 200, 1000))];
		$plan = ContinuityMerge::planProgress($existing, [self::progressRow('f1', 200, 1000)], self::NOW);
		self::assertFalse($plan[0]['write']);
		self::assertFalse($plan[0]['conflict']);
	}

	public function testNewRowIsStored(): void
	{
		$plan = ContinuityMerge::planProgress([], [self::progressRow('f1', 50, 500)], self::NOW);
		self::assertTrue($plan[0]['write']);
		self::assertFalse($plan[0]['conflict']);
	}

	public function testSkewedExistingUpdateLosesToServer(): void
	{
		$existing = ['f1' => self::storedProgress(self::progressRow('f1', 200, 1000))];
		$skewed = self::progressRow('f1', 999, self::NOW + ContinuityMerge::SKEW_MS + 60_000);
		$plan = ContinuityMerge::planProgress($existing, [$skewed], self::NOW);
		self::assertFalse($plan[0]['write']);
		self::assertTrue($plan[0]['conflict']);
	}

	public function testSkewedNewRowIsStoredClampedToServerTime(): void
	{
		$skewed = self::progressRow('f1', 999, self::NOW + ContinuityMerge::SKEW_MS + 60_000);
		$plan = ContinuityMerge::planProgress([], [$skewed], self::NOW);
		self::assertTrue($plan[0]['write']);
		self::assertTrue($plan[0]['conflict']);
		self::assertSame(self::NOW, $plan[0]['row']['updatedAt'], 'a poisoned stamp must not freeze the entity');
	}

	public function testInBatchOrderingLastNewestWins(): void
	{
		$rows = [
			self::progressRow('f1', 111, 1000),
			self::progressRow('f1', 222, 2000),
			self::progressRow('f1', 333, 1500),
		];
		$plan = ContinuityMerge::planProgress([], $rows, self::NOW);
		self::assertTrue($plan[0]['write']);
		self::assertTrue($plan[1]['write']);
		self::assertFalse($plan[2]['write'], 'the third row is older than the second — it cannot overwrite it');
		self::assertTrue($plan[2]['conflict']);
		self::assertSame(222, $plan[2]['row']['positionMs'], 'within one batch the higher stamp keeps winning');
	}

	// ── Playlists + tombstones ──────────────────────────────────────────

	/** @return array<string, mixed> */
	private static function playlistRow(string $uuid, int $updatedAt, ?int $deletedAt = null, array $items = []): array
	{
		return [
			'clientUuid' => $uuid,
			'name' => 'P',
			'sortMode' => 'manual',
			'itemFingerprints' => $items,
			'createdAt' => 100,
			'updatedAt' => $updatedAt,
			'deletedAt' => $deletedAt,
		];
	}

	public function testPlaylistTombstoneDeletesOlderEntity(): void
	{
		$existing = ['p1' => self::playlistRow('p1', 1000) + ['id' => 5, 'serverUpdatedAt' => 1]];
		$tomb = self::playlistRow('p1', 2000, 2000);
		$plan = ContinuityMerge::planPlaylists($existing, [$tomb], self::NOW);
		self::assertTrue($plan[0]['write']);
		self::assertSame(2000, $plan[0]['row']['deletedAt']);
		self::assertSame([], $plan[0]['row']['itemFingerprints'], 'a tombstone carries no items');
	}

	public function testTombstoneCannotBeResurrectedByOlderUpdate(): void
	{
		// IN-01-AC-4: an update not newer than the tombstone is refused.
		$existing = ['p1' => self::playlistRow('p1', 3000, 3000) + ['id' => 5, 'serverUpdatedAt' => 1]];
		$older = self::playlistRow('p1', 2000);
		$plan = ContinuityMerge::planPlaylists($existing, [$older], self::NOW);
		self::assertFalse($plan[0]['write']);
		self::assertTrue($plan[0]['conflict']);
		self::assertSame(3000, $plan[0]['row']['deletedAt']);
	}

	public function testTombstoneResurrectedByStrictlyNewerUpdate(): void
	{
		$existing = ['p1' => self::playlistRow('p1', 3000, 3000) + ['id' => 5, 'serverUpdatedAt' => 1]];
		$newer = self::playlistRow('p1', 4000);
		$plan = ContinuityMerge::planPlaylists($existing, [$newer], self::NOW);
		self::assertTrue($plan[0]['write']);
		self::assertNull($plan[0]['row']['deletedAt']);
	}

	public function testOlderTombstoneDoesNotDeleteNewerEntity(): void
	{
		$existing = ['p1' => self::playlistRow('p1', 3000) + ['id' => 5, 'serverUpdatedAt' => 1]];
		$tomb = self::playlistRow('p1', 2000, 2000);
		$plan = ContinuityMerge::planPlaylists($existing, [$tomb], self::NOW);
		self::assertFalse($plan[0]['write']);
		self::assertTrue($plan[0]['conflict'], 'deleting a newer live entity is a resolved conflict');
		self::assertNull($plan[0]['row']['deletedAt']);
	}

	public function testUnknownPlaylistStoresTombstoneForPropagation(): void
	{
		$plan = ContinuityMerge::planPlaylists([], [self::playlistRow('p9', 2000, 2000)], self::NOW);
		self::assertTrue($plan[0]['write']);
		self::assertSame(2000, $plan[0]['row']['deletedAt']);
	}

	// ── Bookmarks ───────────────────────────────────────────────────────

	/** @return array<string, mixed> */
	private static function bookmarkRow(string $fp, int $pos, int $updatedAt, ?int $deletedAt = null, string $note = 'n'): array
	{
		return [
			'fingerprint' => $fp,
			'positionMs' => $pos,
			'note' => $note,
			'createdAt' => 10,
			'updatedAt' => $updatedAt,
			'deletedAt' => $deletedAt,
		];
	}

	public function testBookmarkMergesPerFingerprintPositionKey(): void
	{
		$key = ContinuityMerge::bookmarkKey('f1', 100);
		$existing = [$key => self::bookmarkRow('f1', 100, 1000) + ['id' => 2]];
		// Same fingerprint, different position → different entity entirely.
		$plan = ContinuityMerge::planBookmarks($existing, [self::bookmarkRow('f1', 200, 2000)], self::NOW);
		self::assertTrue($plan[0]['write']);

		$plan = ContinuityMerge::planBookmarks($existing, [self::bookmarkRow('f1', 100, 2000, null, 'newer')], self::NOW);
		self::assertTrue($plan[0]['write']);
		self::assertSame('newer', $plan[0]['row']['note']);
	}

	public function testBookmarkTombstoneHighWaterMark(): void
	{
		$key = ContinuityMerge::bookmarkKey('f1', 100);
		$existing = [$key => self::bookmarkRow('f1', 100, 3000, 3000) + ['id' => 2]];
		$plan = ContinuityMerge::planBookmarks($existing, [self::bookmarkRow('f1', 100, 2000)], self::NOW);
		self::assertFalse($plan[0]['write']);
		self::assertTrue($plan[0]['conflict']);
		self::assertSame(3000, $plan[0]['row']['deletedAt']);
	}

	// ── Validation / allowlist ──────────────────────────────────────────

	public function testUnknownKeysAreRejected(): void
	{
		$row = self::progressRow('f1', 10, 100) + ['title' => 'leak', 'fileId' => 42, 'path' => '/x'];
		$errors = [];
		ContinuityMerge::validateProgressRows([$row], $errors);
		self::assertSame(['progress[0]' => 'keys_invalid'], $errors);
	}

	public function testFingerprintShapeIsEnforced(): void
	{
		$errors = [];
		foreach (['zz' . substr('a' === 'a' ? str_repeat('0', 62) : '', 0, 62), 'ABCDEF' . str_repeat('0', 58), str_repeat('a', 63), ''] as $bad) {
			$errors = [];
			ContinuityMerge::validateProgressRows([self::progressRow($bad, 1, 1)], $errors);
			self::assertSame(['progress[0].fingerprint' => 'fingerprint_invalid'], $errors, $bad);
		}
		$errors = [];
		$clean = ContinuityMerge::validateProgressRows([self::progressRow(str_repeat('ab', 32), 1, 1)], $errors);
		self::assertSame([], $errors);
		self::assertSame(str_repeat('ab', 32), $clean[0]['fingerprint']);
	}

	public function testNonNumericAndNegativeFieldsRejected(): void
	{
		$errors = [];
		$row = self::progressRow('f1', -1, 100);
		ContinuityMerge::validateProgressRows([$row], $errors);
		self::assertArrayHasKey('progress[0].positionMs', $errors);

		$errors = [];
		$row = self::progressRow('f1', 10, 100);
		$row['updatedAt'] = 'yesterday';
		ContinuityMerge::validateProgressRows([$row], $errors);
		self::assertSame('number_invalid', $errors['progress[0].updatedAt']);
	}

	public function testPlaylistNameCapRejectsNeverTruncates(): void
	{
		// US-022-AC-5 analogue / NN-24: too long → rejected, never trimmed.
		$errors = [];
		$row = self::playlistRow('p1', 100);
		$row['name'] = str_repeat('x', ContinuityMerge::PLAYLIST_NAME_MAX + 1);
		ContinuityMerge::validatePlaylistRows([$row], $errors);
		self::assertSame('name_too_long', $errors['playlists[0].name']);

		$errors = [];
		$row['name'] = str_repeat('x', ContinuityMerge::PLAYLIST_NAME_MAX);
		$clean = ContinuityMerge::validatePlaylistRows([$row], $errors);
		self::assertSame([], $errors);
		self::assertCount(1, $clean);
	}

	public function testSortModeAllowlist(): void
	{
		foreach (ContinuityMerge::SORT_MODES as $mode) {
			$errors = [];
			$row = self::playlistRow('p1', 100);
			$row['sortMode'] = $mode;
			ContinuityMerge::validatePlaylistRows([$row], $errors);
			self::assertSame([], $errors, $mode);
		}
		$errors = [];
		$row = self::playlistRow('p1', 100);
		$row['sortMode'] = 'drop table';
		ContinuityMerge::validatePlaylistRows([$row], $errors);
		self::assertSame('sort_mode_invalid', $errors['playlists[0].sortMode']);
	}

	public function testClientUuidShape(): void
	{
		$errors = [];
		$row = self::playlistRow('../evil', 100);
		ContinuityMerge::validatePlaylistRows([$row], $errors);
		self::assertSame('client_uuid_invalid', $errors['playlists[0].clientUuid']);

		$errors = [];
		$row = self::playlistRow(str_repeat('u', 65), 100);
		ContinuityMerge::validatePlaylistRows([$row], $errors);
		self::assertSame('client_uuid_invalid', $errors['playlists[0].clientUuid']);
	}

	public function testItemFingerprintValidation(): void
	{
		$errors = [];
		$row = self::playlistRow('p1', 100, null, ['ok' . str_repeat('0', 62), 'BAD-FP']);
		$row['itemFingerprints'] = [self::fp('ff'), 'not-a-fingerprint'];
		ContinuityMerge::validatePlaylistRows([$row], $errors);
		self::assertSame('fingerprint_invalid', $errors['playlists[0].itemFingerprints[1]']);
	}

	public function testBookmarkNoteCap(): void
	{
		$errors = [];
		$row = self::bookmarkRow('f1', 1, 1, null, str_repeat('n', ContinuityMerge::BOOKMARK_NOTE_MAX + 1));
		ContinuityMerge::validateBookmarkRows([$row], $errors);
		self::assertSame('note_too_long', $errors['bookmarks[0].note']);
	}

	public function testExtractRowsShapeAndCap(): void
	{
		$error = '';
		self::assertSame([], ContinuityMerge::extractRows(['playlists' => []], 'playlists', 2, $error));
		self::assertSame('', $error);

		$error = '';
		ContinuityMerge::extractRows(['progress' => []], 'playlists', 2, $error);
		self::assertSame('missing_batch', $error);

		$error = '';
		ContinuityMerge::extractRows(['playlists' => [], 'evil' => 1], 'playlists', 2, $error);
		self::assertSame('unexpected_keys', $error);

		$error = '';
		ContinuityMerge::extractRows(['playlists' => 'nope'], 'playlists', 2, $error);
		self::assertSame('not_a_list', $error);

		$error = '';
		ContinuityMerge::extractRows(['playlists' => [1, 2, 3]], 'playlists', 2, $error);
		self::assertSame('batch_too_large', $error);
	}
}
