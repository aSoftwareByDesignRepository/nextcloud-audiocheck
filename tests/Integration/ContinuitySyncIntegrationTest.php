<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Integration;

use OCA\AudioCheck\Exception\AccessDeniedException;
use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\ContinuityService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Test\TestCase;

/**
 * IN-01 / BE-08 against the real DB: LWW merge, tombstone propagation,
 * allowlist + cap atomicity, opt-in gate, erasure, retention, isolation.
 */
final class ContinuitySyncIntegrationTest extends TestCase
{
	private const PASSWORD = 'ac-test-pass-9xK!';
	private const FP_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const FP_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
	private const FP_C = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

	/** @var list<string> */
	private array $createdUsers = [];

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
	}

	protected function tearDown(): void
	{
		if (!isset(\OC::$server)) {
			return;
		}
		/** @var IUserManager $userManager */
		$userManager = \OC::$server->get(IUserManager::class);
		foreach ($this->createdUsers as $uid) {
			if ($userManager->userExists($uid)) {
				$userManager->get($uid)?->delete();
			}
			$this->deleteContinuityRows($uid);
		}
		$this->createdUsers = [];
	}

	private function makeUser(string $suffix, bool $optIn = true): string
	{
		$uid = 'ac_int_cont_' . $suffix;
		/** @var IUserManager $userManager */
		$userManager = \OC::$server->get(IUserManager::class);
		if ($userManager->userExists($uid)) {
			$userManager->get($uid)?->delete();
		}
		$userManager->createUser($uid, self::PASSWORD);
		$this->createdUsers[] = $uid;
		if ($optIn) {
			\OC::$server->get(IConfig::class)->setUserValue($uid, 'audiocheck', 'continuity_enabled', '1');
		}
		return $uid;
	}

	private function service(): ContinuityService
	{
		return \OC::$server->get(ContinuityService::class);
	}

	private function db(): IDBConnection
	{
		return \OC::$server->get(IDBConnection::class);
	}

	private function nowMs(): int
	{
		return time() * 1000;
	}

	/** @return array<string, mixed> */
	private static function progressRow(string $fp, int $positionMs, int $updatedAt): array
	{
		return [
			'fingerprint' => $fp,
			'positionMs' => $positionMs,
			'durationMs' => 600_000,
			'playbackSpeed' => 125,
			'finished' => false,
			'updatedAt' => $updatedAt,
		];
	}

	/** @return array<string, mixed> */
	private static function playlistRow(string $uuid, int $updatedAt, ?int $deletedAt = null, array $items = [], string $name = 'List'): array
	{
		return [
			'clientUuid' => $uuid,
			'name' => $name,
			'sortMode' => 'manual',
			'itemFingerprints' => $items,
			'createdAt' => $updatedAt - 10,
			'updatedAt' => $updatedAt,
			'deletedAt' => $deletedAt,
		];
	}

	/** @return array<string, mixed> */
	private static function bookmarkRow(string $fp, int $pos, int $updatedAt, ?int $deletedAt = null, string $note = 'n1'): array
	{
		return [
			'fingerprint' => $fp,
			'positionMs' => $pos,
			'note' => $note,
			'createdAt' => $updatedAt - 10,
			'updatedAt' => $updatedAt,
			'deletedAt' => $deletedAt,
		];
	}

	private function deleteContinuityRows(string $uid): void
	{
		try {
			$db = $this->db();
			$qb = $db->getQueryBuilder();
			$qb->select('id')->from('ac_continuity_playlists')
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
			$stmt = $qb->executeQuery();
			$ids = [];
			while ($r = $stmt->fetch()) {
				$ids[] = (int)$r['id'];
			}
			$stmt->closeCursor();
			foreach (array_chunk($ids, 500) as $chunk) {
				$qb = $db->getQueryBuilder();
				$qb->delete('ac_continuity_playlist_items')
					->where($qb->expr()->in('playlist_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
				$qb->executeStatement();
			}
			foreach (['ac_continuity_playlists', 'ac_continuity_progress', 'ac_bookmarks'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
				$qb->executeStatement();
			}
		} catch (\Throwable) {
			// best-effort cleanup
		}
	}

	// ── Merge / LWW ─────────────────────────────────────────────────────

	public function testProgressLwwMergeAndSnapshot(): void
	{
		$uid = $this->makeUser('lww');
		$svc = $this->service();
		$t0 = $this->nowMs();

		$winners = $svc->syncProgress($uid, ['progress' => [self::progressRow(self::FP_A, 1000, $t0)]]);
		$this->assertCount(1, $winners);
		$this->assertSame(1000, $winners[0]['positionMs']);
		$this->assertGreaterThan(0, $winners[0]['serverUpdatedAt']);
		$this->assertArrayNotHasKey('conflict', $winners[0]);

		// IN-01-AC-3: an older stamp never overwrites the newer.
		$winners = $svc->syncProgress($uid, ['progress' => [self::progressRow(self::FP_A, 5, $t0 - 500)]]);
		$this->assertSame(1000, $winners[0]['positionMs']);
		$this->assertTrue($winners[0]['conflict'] ?? false);

		$winners = $svc->syncProgress($uid, ['progress' => [self::progressRow(self::FP_A, 4242, $t0 + 500)]]);
		$this->assertSame(4242, $winners[0]['positionMs']);

		$snapshot = $svc->getSnapshot($uid);
		$this->assertTrue($snapshot['enabled']);
		$this->assertCount(1, $snapshot['progress']);
		$this->assertSame(4242, $snapshot['progress'][0]['positionMs']);
		$this->assertSame(self::FP_A, $snapshot['progress'][0]['fingerprint']);
		// The wire allowlist: no internal columns, no user_id.
		$this->assertSame(
			['fingerprint', 'positionMs', 'durationMs', 'playbackSpeed', 'finished', 'updatedAt', 'serverUpdatedAt'],
			array_keys($snapshot['progress'][0]),
		);
	}

	public function testPlaylistCreateUpdateTombstoneAndNoResurrect(): void
	{
		$uid = $this->makeUser('pl');
		$svc = $this->service();
		$t0 = $this->nowMs();

		$svc->syncPlaylists($uid, ['playlists' => [
			self::playlistRow('lp_1', $t0, null, [self::FP_A, self::FP_B], 'Road trips'),
		]]);
		$snap = $svc->getSnapshot($uid);
		$this->assertCount(1, $snap['playlists']);
		$this->assertSame('Road trips', $snap['playlists'][0]['name']);
		$this->assertSame([self::FP_A, self::FP_B], $snap['playlists'][0]['itemFingerprints']);

		// Newer update replaces items as a whole.
		$svc->syncPlaylists($uid, ['playlists' => [
			self::playlistRow('lp_1', $t0 + 1000, null, [self::FP_C], 'Road trips 2'),
		]]);
		$snap = $svc->getSnapshot($uid);
		$this->assertSame([self::FP_C], $snap['playlists'][0]['itemFingerprints']);
		$this->assertSame('Road trips 2', $snap['playlists'][0]['name']);

		// IN-01-AC-4: tombstone propagates and an older update cannot resurrect.
		$svc->syncPlaylists($uid, ['playlists' => [
			self::playlistRow('lp_1', $t0 + 2000, $t0 + 2000),
		]]);
		$winners = $svc->syncPlaylists($uid, ['playlists' => [
			self::playlistRow('lp_1', $t0 + 1500, null, [self::FP_A], 'Resurrect me'),
		]]);
		$this->assertSame($t0 + 2000, $winners[0]['deletedAt']);

		$snap = $svc->getSnapshot($uid);
		$this->assertSame($t0 + 2000, $snap['playlists'][0]['deletedAt']);
		$this->assertSame([], $snap['playlists'][0]['itemFingerprints']);
	}

	public function testDeletePlaylistEndpointWritesTombstone(): void
	{
		$uid = $this->makeUser('del');
		$svc = $this->service();
		$t0 = $this->nowMs();

		$svc->syncPlaylists($uid, ['playlists' => [self::playlistRow('lp_9', $t0)]]);
		$svc->deletePlaylist($uid, 'lp_9');
		$snap = $svc->getSnapshot($uid);
		$this->assertNotNull($snap['playlists'][0]['deletedAt']);

		// Uniform 404 for malformed/foreign-shaped uuids.
		try {
			$svc->deletePlaylist($uid, '../escape');
			$this->fail('malformed uuid must 404');
		} catch (NotFoundException) {
			$this->addToAssertionCount(1);
		}
	}

	public function testBookmarkSyncMerge(): void
	{
		$uid = $this->makeUser('bm');
		$svc = $this->service();
		$t0 = $this->nowMs();

		$svc->syncBookmarks($uid, ['bookmarks' => [self::bookmarkRow(self::FP_A, 60_000, $t0, null, 'chapter 3')]]);
		$snap = $svc->getSnapshot($uid);
		$this->assertCount(1, $snap['bookmarks']);
		$this->assertSame('chapter 3', $snap['bookmarks'][0]['note']);

		// Tombstone wins over an older live write.
		$svc->syncBookmarks($uid, ['bookmarks' => [self::bookmarkRow(self::FP_A, 60_000, $t0 + 500, $t0 + 500)]]);
		$snap = $svc->getSnapshot($uid);
		$this->assertSame($t0 + 500, $snap['bookmarks'][0]['deletedAt']);

		// The fingerprint row keeps exactly one identity (A-05).
		$qb = $this->db()->getQueryBuilder();
		$qb->select('file_id', 'fingerprint')->from('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$row = $qb->executeQuery()->fetch();
		$this->assertNull($row['file_id']);
		$this->assertSame(self::FP_A, $row['fingerprint']);
	}

	// ── Opt-in gate / allowlist / caps ──────────────────────────────────

	public function testOptOutRejectsWritesButErasureStillWorks(): void
	{
		$uid = $this->makeUser('optout', false);
		$svc = $this->service();
		$t0 = $this->nowMs();

		$this->assertFalse($svc->getSnapshot($uid)['enabled']);
		foreach ([
			fn () => $svc->syncProgress($uid, ['progress' => [self::progressRow(self::FP_A, 1, $t0)]]),
			fn () => $svc->syncPlaylists($uid, ['playlists' => [self::playlistRow('lp_1', $t0)]]),
			fn () => $svc->syncBookmarks($uid, ['bookmarks' => [self::bookmarkRow(self::FP_A, 1, $t0)]]),
			fn () => $svc->deletePlaylist($uid, 'lp_1'),
		] as $call) {
			try {
				$call();
				$this->fail('writes must be rejected without opt-in');
			} catch (AccessDeniedException) {
				$this->addToAssertionCount(1);
			}
		}
		// Erasure path stays open.
		$svc->deleteAll($uid);
		$this->addToAssertionCount(1);
	}

	public function testAllowlistRejectionIsAtomic(): void
	{
		$uid = $this->makeUser('allow');
		$svc = $this->service();
		$t0 = $this->nowMs();

		$evil = self::progressRow(self::FP_A, 1, $t0) + ['title' => 'smuggled', 'path' => '/tmp/x'];
		try {
			$svc->syncProgress($uid, ['progress' => [self::progressRow(self::FP_B, 2, $t0), $evil]]);
			$this->fail('foreign fields must be rejected');
		} catch (ValidationException $e) {
			$this->assertSame(['progress[1]' => 'keys_invalid'], $e->getFields());
		}
		// Nothing from the batch landed — atomic refusal.
		$this->assertSame([], $svc->getSnapshot($uid)['progress']);
	}

	public function testBatchCapRejectsAtomically(): void
	{
		$uid = $this->makeUser('cap');
		$svc = $this->service();
		$t0 = $this->nowMs();

		$rows = [];
		for ($i = 0; $i < ContinuityService::MAX_PROGRESS_BATCH + 1; $i++) {
			$rows[] = self::progressRow(str_pad(dechex($i), 64, '0', STR_PAD_LEFT), $i, $t0);
		}
		try {
			$svc->syncProgress($uid, ['progress' => $rows]);
			$this->fail('over-cap batch must be refused');
		} catch (ValidationException) {
			$this->addToAssertionCount(1);
		}
		$this->assertSame([], $svc->getSnapshot($uid)['progress']);
	}

	public function testPerUserProgressCapIsEnforced(): void
	{
		$uid = $this->makeUser('rowcap');
		$svc = $this->service();
		$t0 = $this->nowMs();

		// Seed exactly the cap via SQL — pushing 20k rows through the API
		// would be needlessly slow.
		$db = $this->db();
		for ($i = 0; $i < ContinuityService::MAX_PROGRESS_ROWS; $i++) {
			$qb = $db->getQueryBuilder();
			$qb->insert('ac_continuity_progress')->values([
				'user_id' => $qb->createNamedParameter($uid),
				'fingerprint' => $qb->createNamedParameter(hash('sha256', 'cap-' . $i)),
				'position_ms' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
				'duration_ms' => $qb->createNamedParameter(1, \PDO::PARAM_INT),
				'playback_speed' => $qb->createNamedParameter(100, \PDO::PARAM_INT),
				'finished' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
				'client_updated_at' => $qb->createNamedParameter($t0, \PDO::PARAM_INT),
				'server_updated_at' => $qb->createNamedParameter($t0, \PDO::PARAM_INT),
			]);
			$qb->executeStatement();
		}

		try {
			$svc->syncProgress($uid, ['progress' => [self::progressRow(self::FP_A, 1, $t0 + 1)]]);
			$this->fail('row cap must reject the insert');
		} catch (ValidationException) {
			$this->addToAssertionCount(1);
		}
		// An update to an existing fingerprint still merges fine under the cap.
		$existing = hash('sha256', 'cap-0');
		$winners = $svc->syncProgress($uid, ['progress' => [self::progressRow($existing, 77, $t0 + 1)]]);
		$this->assertSame(77, $winners[0]['positionMs']);
	}

	// ── Erasure / isolation / retention ─────────────────────────────────

	public function testDeleteAllWipesEveryContinuityRow(): void
	{
		$uid = $this->makeUser('wipe');
		$svc = $this->service();
		$t0 = $this->nowMs();

		$svc->syncProgress($uid, ['progress' => [self::progressRow(self::FP_A, 1, $t0)]]);
		$svc->syncPlaylists($uid, ['playlists' => [self::playlistRow('lp_1', $t0, null, [self::FP_A])]]);
		$svc->syncBookmarks($uid, ['bookmarks' => [self::bookmarkRow(self::FP_B, 5, $t0)]]);

		// ac_continuity_playlist_items has no user_id — capture the
		// playlist ids before erasure to prove their items went too.
		$qb = $this->db()->getQueryBuilder();
		$qb->select('id')->from('ac_continuity_playlists')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$stmt = $qb->executeQuery();
		$playlistIds = [];
		while ($r = $stmt->fetch()) {
			$playlistIds[] = (int)$r['id'];
		}
		$stmt->closeCursor();
		$this->assertNotEmpty($playlistIds);

		$svc->deleteAll($uid);
		$snap = $svc->getSnapshot($uid);
		$this->assertSame([], $snap['progress']);
		$this->assertSame([], $snap['playlists']);
		$this->assertSame([], $snap['bookmarks']);

		foreach (['ac_continuity_progress', 'ac_continuity_playlists', 'ac_bookmarks'] as $table) {
			$qb = $this->db()->getQueryBuilder();
			$qb->selectAlias($qb->func()->count('*'), 'c')->from($table)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
			$this->assertSame(0, (int)$qb->executeQuery()->fetchOne(), $table);
		}
		$qb = $this->db()->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('*'), 'c')->from('ac_continuity_playlist_items')
			->where($qb->expr()->in('playlist_id', $qb->createNamedParameter($playlistIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$this->assertSame(0, (int)$qb->executeQuery()->fetchOne(), 'orphan playlist items');
	}

	public function testPurgeUserMatchesDeleteAll(): void
	{
		$uid = $this->makeUser('purge');
		$svc = $this->service();
		$t0 = $this->nowMs();
		$svc->syncProgress($uid, ['progress' => [self::progressRow(self::FP_A, 1, $t0)]]);
		$svc->purgeUser($uid);
		$this->assertSame([], $svc->getSnapshot($uid)['progress']);
	}

	public function testUserIsolation(): void
	{
		$a = $this->makeUser('isoa');
		$b = $this->makeUser('isob');
		$svc = $this->service();
		$t0 = $this->nowMs();

		$svc->syncProgress($a, ['progress' => [self::progressRow(self::FP_A, 111, $t0)]]);
		$svc->syncPlaylists($a, ['playlists' => [self::playlistRow('lp_same', $t0, null, [], 'Alice list')]]);
		$snapB = $svc->getSnapshot($b);
		$this->assertSame([], $snapB['progress']);
		$this->assertSame([], $snapB['playlists']);

		// Same client_uuid on another user is a different entity, not a clash.
		$svc->syncPlaylists($b, ['playlists' => [self::playlistRow('lp_same', $t0, null, [], 'Bob list')]]);
		$this->assertSame('Bob list', $svc->getSnapshot($b)['playlists'][0]['name']);
		$this->assertSame('Alice list', $svc->getSnapshot($a)['playlists'][0]['name']);
	}

	public function testRetentionPurgesOnlyOldTombstones(): void
	{
		$uid = $this->makeUser('reten');
		$svc = $this->service();
		$t0 = $this->nowMs();
		$old = $t0 - ContinuityService::TOMBSTONE_TTL_MS - 86_400_000;

		$svc->syncPlaylists($uid, ['playlists' => [self::playlistRow('lp_dead', $t0, null, [self::FP_A])]]);
		$svc->deletePlaylist($uid, 'lp_dead');
		$svc->syncBookmarks($uid, ['bookmarks' => [self::bookmarkRow(self::FP_A, 1, $t0, $t0)]]);

		// Age the tombstones past the retention window by direct SQL.
		$db = $this->db();
		foreach (['ac_continuity_playlists', 'ac_bookmarks'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->update($table)
				->set('deleted_at', $qb->createNamedParameter($old, \PDO::PARAM_INT))
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
				->andWhere($qb->expr()->isNotNull('deleted_at'));
			$qb->executeStatement();
		}
		$svc->syncPlaylists($uid, ['playlists' => [self::playlistRow('lp_fresh_tomb', $t0, $t0)]]);

		$purged = $svc->purgeExpiredTombstones();
		$this->assertSame(1, $purged['playlists']);
		$this->assertGreaterThanOrEqual(1, $purged['bookmarks']);

		$snap = $svc->getSnapshot($uid);
		$uuids = array_column($snap['playlists'], 'clientUuid');
		$this->assertSame(['lp_fresh_tomb'], $uuids, 'a fresh tombstone survives the sweep');
	}

	public function testWinningPushEchoCarriesServerStamp(): void
	{
		$uid = $this->makeUser('echo');
		$svc = $this->service();
		$winners = $svc->syncProgress($uid, ['progress' => [self::progressRow(self::FP_A, 10, $this->nowMs())]]);
		$this->assertArrayHasKey('serverUpdatedAt', $winners[0]);
		$this->assertGreaterThan(0, $winners[0]['serverUpdatedAt']);
	}
}
