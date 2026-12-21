<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Integration;

use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\BookmarkService;
use OCA\AudioCheck\Service\FileAccessService;
use OCA\AudioCheck\Tests\Shim\IntegrationTestUsers;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * UX-03 / BE-15 server half: create/list/update/delete, clientUuid
 * idempotency (AC-9), ±1 s merge, note cap (AC-3), uniform 404 (AC-4),
 * track-deletion cascade + lazy prune (AC-5), dual identity, tombstones.
 *
 * Every test uses a fresh uid — a delete→recreate cycle in one process
 * leaves a stale lazy folder mount, so the suite never reuses uids
 * (same convention as the playlist/listened fixtures).
 */
final class BookmarkIntegrationTest extends TestCase
{
	private const PASSWORD = 'ac-test-pass-9xK!';

	/** @var list<string> */
	private array $createdUsers = [];

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker with NEXTCLOUD_ROOT).');
		}
		$this->createdUsers = [];
		$this->purgeFixtureRows();
	}

	protected function tearDown(): void
	{
		IntegrationTestUsers::clearSession();
		$this->purgeFixtureRows();
		IntegrationTestUsers::remove(...$this->createdUsers);
		$this->createdUsers = [];
	}

	// ── fixtures ─────────────────────────────────────────────────────────

	private function db(): IDBConnection
	{
		return \OC::$server->get(IDBConnection::class);
	}

	private function service(): BookmarkService
	{
		return \OC::$server->get(BookmarkService::class);
	}

	private function makeUser(string $suffix): string
	{
		$uid = 'ac_bm_' . $suffix;
		$user = IntegrationTestUsers::create($uid, self::PASSWORD);
		$this->createdUsers[] = $uid;
		// A logged-in session mounts + initializes the user FS (skeleton home).
		IntegrationTestUsers::loginAs($user);
		return $uid;
	}

	/**
	 * Real audio file + ac_tracks/ac_file_meta index rows so the file_id
	 * identity is a "visible audio track" with a known duration.
	 *
	 * @return array{0:int,1:int} [fileId, metaId]
	 */
	private function createTrackFixture(string $userId, string $name = 'bm-track.mp3', int $durationMs = 180000): array
	{
		/** @var FileAccessService $access */
		$access = \OC::$server->get(FileAccessService::class);
		$folder = $access->getUserFolder($userId);
		if ($folder->nodeExists($name)) {
			$folder->get($name)->delete();
		}
		$file = $folder->newFile($name);
		$file->putContent($this->minimalMp3Bytes());
		$fileId = (int)$file->getId();
		self::assertGreaterThan(0, $fileId);

		$db = $this->db();
		$now = time();
		$qb = $db->getQueryBuilder();
		$qb->insert('ac_file_meta')
			->values([
				'file_id' => $qb->createNamedParameter($fileId, \PDO::PARAM_INT),
				'etag' => $qb->createNamedParameter('bmtest' . $fileId),
				'mimetype' => $qb->createNamedParameter('audio/mpeg'),
				'kind' => $qb->createNamedParameter('audiobook'),
				'duration_ms' => $qb->createNamedParameter($durationMs, \PDO::PARAM_INT),
				'bitrate' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
				'has_chapters' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
				'cover_state' => $qb->createNamedParameter('none'),
				'analyzed_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
			]);
		$qb->executeStatement();
		$metaId = (int)$qb->getLastInsertId();

		$qb = $db->getQueryBuilder();
		$qb->insert('ac_tracks')
			->values([
				'user_id' => $qb->createNamedParameter($userId),
				'file_id' => $qb->createNamedParameter($fileId, \PDO::PARAM_INT),
				'meta_id' => $qb->createNamedParameter($metaId, \PDO::PARAM_INT),
				'rel_path' => $qb->createNamedParameter('/' . $name),
				'file_name' => $qb->createNamedParameter($name),
				'file_name_norm' => $qb->createNamedParameter(strtolower($name)),
				'mtime' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
				'size' => $qb->createNamedParameter(64, \PDO::PARAM_INT),
				'etag' => $qb->createNamedParameter($file->getEtag()),
				'added_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
				'last_seen_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
			]);
		$qb->executeStatement();

		return [$fileId, $metaId];
	}

	private function purgeFixtureRows(): void
	{
		if (!isset(\OC::$server)) {
			return;
		}
		$db = $this->db();
		foreach (['ac_bookmarks', 'ac_tracks'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->like('user_id', $qb->createNamedParameter('ac_bm_%')));
			$qb->executeStatement();
		}
		// ac_file_meta is shared (no user_id); drop fixture metas by etag tag.
		$qb = $db->getQueryBuilder();
		$qb->delete('ac_file_meta')->where($qb->expr()->like('etag', $qb->createNamedParameter('bmtest%')));
		$qb->executeStatement();
	}

	private function minimalMp3Bytes(): string
	{
		return "ID3\x03\x00\x00\x00\x00\x00\x00"
			. "\xFF\xFB\x90\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";
	}

	private function countRows(string $userId): int
	{
		$qb = $this->db()->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))
			->from('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	private function deleteTrackRow(string $userId, int $fileId): void
	{
		$qb = $this->db()->getQueryBuilder();
		$qb->delete('ac_tracks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	// ── CRUD ─────────────────────────────────────────────────────────────

	public function testCreateListUpdateDeleteRoundTrip(): void
	{
		$owner = $this->makeUser('roundtrip');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		$created = $svc->createBookmark($owner, $fileId, null, 61000, 'chapter start', 'bm-uuid-1');
		self::assertGreaterThan(0, $created['id']);
		self::assertSame($fileId, $created['fileId']);
		self::assertNull($created['fingerprint']);
		self::assertSame(61000, $created['positionMs']);
		self::assertSame('chapter start', $created['note']);
		self::assertNull($created['deletedAt']);

		$list = $svc->listBookmarks($owner, $fileId);
		self::assertCount(1, $list);
		self::assertSame($created['id'], $list[0]['id']);

		$updated = $svc->updateBookmark($owner, (int)$created['id'], 62000, 'better note');
		self::assertSame(62000, $updated['positionMs']);
		self::assertSame('better note', $updated['note']);
		self::assertGreaterThanOrEqual($created['updatedAt'], $updated['updatedAt']);

		$deleted = $svc->deleteBookmark($owner, (int)$created['id']);
		self::assertNotNull($deleted['deletedAt']);
		self::assertSame([], $svc->listBookmarks($owner, $fileId));

		// 404 after delete — update and delete both collapse to NotFound.
		foreach ([
			fn () => $svc->updateBookmark($owner, (int)$created['id'], 1, null),
			fn () => $svc->deleteBookmark($owner, (int)$created['id']),
		] as $op) {
			try {
				$op();
				self::fail('Expected NotFoundException after tombstone');
			} catch (NotFoundException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testClientUuidReplayIsIdempotent(): void
	{
		$owner = $this->makeUser('replay');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		$first = $svc->createBookmark($owner, $fileId, null, 5000, 'n', 'replay-uuid');
		$second = $svc->createBookmark($owner, $fileId, null, 9000, 'other', 'replay-uuid');
		self::assertSame($first['id'], $second['id']);
		self::assertSame(5000, $second['positionMs'], 'replay returns the stored row unchanged');
		self::assertSame(1, $this->countRows($owner));
	}

	public function testTombstoneWinsOverStaleCreateReplay(): void
	{
		$owner = $this->makeUser('tombstone');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		$created = $svc->createBookmark($owner, $fileId, null, 5000, null, 'tb-uuid');
		$svc->deleteBookmark($owner, (int)$created['id']);

		// A stale outbox create replay must not resurrect the bookmark.
		$replayed = $svc->createBookmark($owner, $fileId, null, 5000, null, 'tb-uuid');
		self::assertSame($created['id'], $replayed['id']);
		self::assertNotNull($replayed['deletedAt']);
		self::assertSame(1, $this->countRows($owner));
		self::assertSame([], $svc->listBookmarks($owner, $fileId));
	}

	public function testMergeWithinOneSecondWindow(): void
	{
		$owner = $this->makeUser('merge');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		$first = $svc->createBookmark($owner, $fileId, null, 50000, 'first', 'm-1');
		// +600 ms → merge into the same row (new note/position win).
		$merged = $svc->createBookmark($owner, $fileId, null, 50600, 'merged', 'm-2');
		self::assertSame($first['id'], $merged['id']);
		self::assertSame(50600, $merged['positionMs']);
		self::assertSame('merged', $merged['note']);
		self::assertSame(1, $this->countRows($owner));

		// Exactly at the window edge still merges; beyond it inserts.
		$edge = $svc->createBookmark($owner, $fileId, null, 51600, 'edge', 'm-3');
		self::assertSame($first['id'], $edge['id'], 'position exactly +1000 ms must merge');
		$far = $svc->createBookmark($owner, $fileId, null, 53000, 'far', 'm-4');
		self::assertNotSame($first['id'], $far['id'], '+1400 ms must insert a new row');
		self::assertSame(2, $this->countRows($owner));
	}

	public function testNoteCapRejectsWithoutStoring(): void
	{
		$owner = $this->makeUser('notecap');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		try {
			$svc->createBookmark($owner, $fileId, null, 1000, str_repeat('x', 1001), 'cap-1');
			self::fail('Expected ValidationException for 1001-char note');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('note', $e->getFields() ?? []);
		}
		self::assertSame(0, $this->countRows($owner), 'rejected note must not be stored (AC-3)');

		$ok = $svc->createBookmark($owner, $fileId, null, 1000, str_repeat('x', 1000), 'cap-2');
		self::assertSame(str_repeat('x', 1000), $ok['note']);
	}

	public function testXssNoteStoredAsRawText(): void
	{
		// TH-03: stored verbatim; escaping is the renderer's job.
		$owner = $this->makeUser('xss');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		$payload = '<img src=x onerror=alert(1)>';
		$created = $svc->createBookmark($owner, $fileId, null, 1000, $payload, 'xss-1');
		self::assertSame($payload, $created['note']);
		$list = $svc->listBookmarks($owner, $fileId);
		self::assertSame($payload, $list[0]['note']);
	}

	public function testUniform404ForForeignAndMissingIds(): void
	{
		$owner = $this->makeUser('u404own');
		$other = $this->makeUser('u404att');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		$created = $svc->createBookmark($owner, $fileId, null, 5000, null, 'own-1');
		$id = (int)$created['id'];
		$missingId = $id + 999;

		// Foreign id and missing id collapse to the same exception (the
		// controller boundary serializes both to the identical 404 body).
		foreach (['foreign' => [$other, $id], 'missing' => [$owner, $missingId]] as $label => [$uid, $bid]) {
			foreach (['update' => fn () => $svc->updateBookmark($uid, $bid, 1, 'x'), 'delete' => fn () => $svc->deleteBookmark($uid, $bid)] as $op) {
				try {
					$op();
					self::fail("Expected NotFoundException for $label id");
				} catch (NotFoundException) {
					$this->addToAssertionCount(1);
				}
			}
		}
		// The other user's list never leaks the row.
		self::assertSame([], $svc->listBookmarks($other, $fileId));
		self::assertSame([], $svc->listBookmarks($other));
	}

	public function testCreateRejectsForeignOrUntrackedFile(): void
	{
		$owner = $this->makeUser('fown');
		$other = $this->makeUser('fatt');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		// Another user's file → uniform not-found, no bookmark.
		try {
			$svc->createBookmark($other, $fileId, null, 1000, null, 'f-1');
			self::fail('Expected NotFoundException for foreign fileId');
		} catch (NotFoundException) {
			$this->addToAssertionCount(1);
		}

		// Readable audio but not an indexed track → also not-found.
		/** @var FileAccessService $access */
		$access = \OC::$server->get(FileAccessService::class);
		$file = $access->getUserFolder($owner)->newFile('bm-unindexed.mp3');
		$file->putContent($this->minimalMp3Bytes());
		try {
			$svc->createBookmark($owner, (int)$file->getId(), null, 1000, null, 'f-2');
			self::fail('Expected NotFoundException for unindexed audio file');
		} catch (NotFoundException) {
			$this->addToAssertionCount(1);
		}
	}

	public function testTrackDeletionCascadeLazyPruneAndPurgeFile(): void
	{
		$owner = $this->makeUser('cascade');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		$created = $svc->createBookmark($owner, $fileId, null, 5000, null, 'cas-1');
		$this->deleteTrackRow($owner, $fileId);

		// Lazy prune on read: gone from list and from the addressed routes.
		self::assertSame([], $svc->listBookmarks($owner, $fileId));
		try {
			$svc->updateBookmark($owner, (int)$created['id'], 10, null);
			self::fail('Expected NotFoundException for orphaned bookmark');
		} catch (NotFoundException) {
			$this->addToAssertionCount(1);
		}

		// Eager cascade hook (wired into the track-removal path).
		self::assertSame(1, $svc->purgeFile($owner, $fileId));
		self::assertSame(0, $this->countRows($owner));
	}

	public function testFingerprintIdentityAndFilter(): void
	{
		$owner = $this->makeUser('fp');
		$svc = $this->service();
		$fp = str_repeat('0123456789abcdef', 4);

		$created = $svc->createBookmark($owner, null, $fp, 42000, 'local note', 'fp-1');
		self::assertNull($created['fileId']);
		self::assertSame($fp, $created['fingerprint']);

		$byFp = $svc->listBookmarks($owner, null, $fp);
		self::assertCount(1, $byFp);
		$all = $svc->listBookmarks($owner);
		self::assertCount(1, $all);

		// ±1 s merge applies to the fingerprint identity too.
		$merged = $svc->createBookmark($owner, null, $fp, 42400, 'merged note', 'fp-2');
		self::assertSame($created['id'], $merged['id']);
		self::assertSame('merged note', $merged['note']);
		self::assertSame(1, $this->countRows($owner));
	}

	public function testExactlyOneIdentityEnforcedOnCreate(): void
	{
		$owner = $this->makeUser('xor');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();
		$fp = str_repeat('a', 64);

		foreach ([[$fileId, $fp], [null, null]] as [$fid, $f]) {
			try {
				$svc->createBookmark($owner, $fid, $f, 1000, null, 'xor-' . ($fid ?? 'n'));
				self::fail('Expected ValidationException for both/neither identity');
			} catch (ValidationException) {
				$this->addToAssertionCount(1);
			}
		}
		self::assertSame(0, $this->countRows($owner));
	}

	public function testPositionClampedToDuration(): void
	{
		$owner = $this->makeUser('clamp');
		[$fileId] = $this->createTrackFixture($owner, 'bm-clamp.mp3', 60000);
		$svc = $this->service();

		$created = $svc->createBookmark($owner, $fileId, null, 999999, null, 'cl-1');
		self::assertSame(60000, $created['positionMs'], 'write-time clamp to duration');
		$updated = $svc->updateBookmark($owner, (int)$created['id'], -50, null);
		self::assertSame(0, $updated['positionMs']);
	}

	public function testUpdateClearsNote(): void
	{
		$owner = $this->makeUser('clearnote');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		$created = $svc->createBookmark($owner, $fileId, null, 1000, 'has note', 'clr-1');
		$cleared = $svc->updateBookmark($owner, (int)$created['id'], null, '');
		self::assertNull($cleared['note']);
	}

	public function testPerUserCapRefusesNewRows(): void
	{
		$owner = $this->makeUser('cap');
		[$fileId] = $this->createTrackFixture($owner);
		$svc = $this->service();

		// Seed the cap with file_id-shaped rows (multi-row INSERT for speed;
		// raw SQL confined to the test fixture, not the module).
		$db = $this->db();
		$now = time();
		$remaining = BookmarkService::MAX_PER_USER;
		while ($remaining > 0) {
			$batch = min(500, $remaining);
			$values = [];
			for ($i = 0; $i < $batch; $i++) {
				$n = BookmarkService::MAX_PER_USER - $remaining + $i;
				$values[] = "('{$owner}', 'cap-uuid-{$n}', {$fileId}, {$n}, {$now}, {$now})";
			}
			$remaining -= $batch;
			$db->prepare(
				'INSERT INTO *PREFIX*ac_bookmarks (user_id, client_uuid, file_id, position_ms, created_at, updated_at) VALUES '
				. implode(',', $values)
			)->execute();
		}

		try {
			$svc->createBookmark($owner, $fileId, null, 123456, null, 'over-cap');
			self::fail('Expected ValidationException beyond the per-user cap');
		} catch (ValidationException) {
			$this->addToAssertionCount(1);
		}
		self::assertSame(BookmarkService::MAX_PER_USER, $this->countRows($owner));
	}
}
