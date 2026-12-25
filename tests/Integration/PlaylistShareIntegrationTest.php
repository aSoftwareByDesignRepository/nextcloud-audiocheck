<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Integration;

use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Service\FileAccessService;
use OCA\AudioCheck\Service\PlaylistService;
use OCA\AudioCheck\Service\PlaylistShareService;
use OCA\AudioCheck\Tests\Shim\IntegrationTestUsers;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use Test\TestCase;

/**
 * IN-05 / BE-07: playlist sharing — permission matrix, live group
 * membership, idempotent upsert, caps, pagination, uniform 404, lifecycle
 * purge, shared-with-me listing fields.
 */
final class PlaylistShareIntegrationTest extends TestCase
{
	private const OWNER = 'ac_sh_owner';
	private const BOB = 'ac_sh_bob';
	private const CAROL = 'ac_sh_carol';
	private const EXTRA = 'ac_sh_extra';
	private const PASSWORD = 'ac-test-pass-9xK!';
	private const GROUP = 'ac_sh_group';

	private PlaylistShareService $shares;
	private PlaylistService $playlists;
	private IDBConnection $db;

	/** Registering OCA\Notifications\App twice would double-insert rows. */
	private static bool $notificationStorageRegistered = false;

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker with NEXTCLOUD_ROOT).');
		}
		IntegrationTestUsers::remove(self::OWNER, self::BOB, self::CAROL, self::EXTRA);
		$this->removeGroup(self::GROUP);
		$this->shares = \OC::$server->get(PlaylistShareService::class);
		$this->playlists = \OC::$server->get(PlaylistService::class);
		$this->db = \OC::$server->get(IDBConnection::class);
		$this->ensureNotificationStorage();
	}

	/**
	 * The phpunit bootstrap loads lib/base.php but does not run every app's
	 * register()/boot(), so the `notifications` app never calls
	 * IManager::registerApp() and notify() would be a silent no-op. Register
	 * its storage handler the way app boot does in production.
	 */
	private function ensureNotificationStorage(): void
	{
		if (self::$notificationStorageRegistered) {
			return;
		}
		if (class_exists(\OCA\Notifications\App::class)) {
			\OC::$server->get(\OCP\Notification\IManager::class)->registerApp(\OCA\Notifications\App::class);
		}
		self::$notificationStorageRegistered = true;
	}

	protected function tearDown(): void
	{
		IntegrationTestUsers::clearSession();
		IntegrationTestUsers::remove(self::OWNER, self::BOB, self::CAROL, self::EXTRA);
		$this->removeGroup(self::GROUP);
	}

	private function removeGroup(string $gid): void
	{
		/** @var IGroupManager $gm */
		$gm = \OC::$server->get(IGroupManager::class);
		$gm->get($gid)?->delete();
	}

	private function shareCount(int $playlistId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'c'))->from('ac_playlist_shares')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function shareRowsFor(string $with): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ac_playlist_shares')
			->where($qb->expr()->eq('share_with', $qb->createNamedParameter($with)));
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = $row;
		}
		$result->closeCursor();
		return $rows;
	}

	private function notificationCount(string $uid, int $playlistId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('notification_id', 'c'))->from('notifications')
			->where($qb->expr()->eq('app', $qb->createNamedParameter('audiocheck')))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('subject', $qb->createNamedParameter('playlist_shared')))
			->andWhere($qb->expr()->eq('object_id', $qb->createNamedParameter((string)$playlistId)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	// ── IN-05-AC-1: read share → recipient lists/reads, mutation → 404 ────

	public function testReadShareRecipientCanReadButNotMutate(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::BOB, self::PASSWORD);

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Shared list');
		$pid = (int)$playlist['id'];

		$this->shares->upsertShare(self::OWNER, $pid, 'user', self::BOB, 1);

		// Bob lists it under shared entries with owner/permission/shared fields.
		$shared = $this->playlists->listSharedWithMe(self::BOB);
		$this->assertCount(1, $shared);
		$this->assertSame($pid, $shared[0]['id']);
		$this->assertSame(self::OWNER, $shared[0]['owner']);
		$this->assertSame(1, $shared[0]['permission']);
		$this->assertTrue($shared[0]['shared']);

		// Also visible in the merged listPlaylists response.
		$all = $this->playlists->listPlaylists(self::BOB);
		$this->assertCount(1, array_filter($all, static fn (array $p): bool => $p['id'] === $pid && $p['shared'] === true));

		// Bob can read the playlist.
		$read = $this->playlists->getPlaylist(self::BOB, $pid);
		$this->assertSame(1, $read['permission']);
		$this->assertTrue($read['shared']);
		$this->assertSame(self::OWNER, $read['owner']);

		// Bob cannot mutate items → uniform 404, no row written.
		try {
			$this->playlists->addItem(self::BOB, $pid, 12345);
			$this->fail('read recipient must not add items');
		} catch (NotFoundException) {
			$this->addToAssertionCount(1);
		}
		$full = $this->playlists->getPlaylist(self::OWNER, $pid);
		$this->assertCount(0, $full['items']);

		// Bob cannot rename, delete, or manage shares → uniform 404 everywhere.
		foreach ([
			fn () => $this->playlists->updatePlaylist(self::BOB, $pid, ['name' => 'Hijack']),
			fn () => $this->playlists->deletePlaylist(self::BOB, $pid),
			fn () => $this->shares->listShares(self::BOB, $pid),
			fn () => $this->shares->upsertShare(self::BOB, $pid, 'user', self::CAROL, 2),
		] as $op) {
			try {
				$op();
				$this->fail('read recipient must not manage the playlist');
			} catch (NotFoundException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	// ── IN-05-AC-2: edit recipient adds/reorders; re-share → 404 ──────────

	public function testEditRecipientCanAddAndReorderButNotReshare(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::BOB, self::PASSWORD);

		/** @var FileAccessService $access */
		$access = \OC::$server->get(FileAccessService::class);
		$f1 = $access->getUserFolder(self::BOB)->newFile('bob-1.mp3');
		$f1->putContent($this->minimalMp3Bytes());
		$f2 = $access->getUserFolder(self::BOB)->newFile('bob-2.mp3');
		$f2->putContent($this->minimalMp3Bytes());

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Collab');
		$pid = (int)$playlist['id'];
		$this->shares->upsertShare(self::OWNER, $pid, 'user', self::BOB, 2);

		$full = $this->playlists->addItem(self::BOB, $pid, (int)$f1->getId());
		$full = $this->playlists->addItem(self::BOB, $pid, (int)$f2->getId());
		$this->assertCount(2, $full['items']);
		$ids = array_map(static fn (array $i): int => (int)$i['id'], $full['items']);

		// Reorder by the edit recipient works and bumps updated_at.
		$reordered = $this->playlists->reorderItems(self::BOB, $pid, array_reverse($ids));
		$this->assertSame(array_reverse($ids), array_map(static fn (array $i): int => (int)$i['id'], $reordered['items']));

		// But a recipient — even with edit — cannot re-share (NN-23).
		try {
			$this->shares->upsertShare(self::BOB, $pid, 'user', self::CAROL, 2);
			$this->fail('edit recipient must not re-share');
		} catch (NotFoundException) {
			$this->addToAssertionCount(1);
		}
		$this->assertSame(1, $this->shareCount($pid));

		// … nor delete the playlist.
		try {
			$this->playlists->deletePlaylist(self::BOB, $pid);
			$this->fail('edit recipient must not delete the playlist');
		} catch (NotFoundException) {
			$this->addToAssertionCount(1);
		}
	}

	// ── IN-05-AC-3: live group membership ─────────────────────────────────

	public function testGroupShareResolvesMembershipLive(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::CAROL, self::PASSWORD);

		/** @var IGroupManager $gm */
		$gm = \OC::$server->get(IGroupManager::class);
		$group = $gm->createGroup(self::GROUP);
		$group->addUser(\OC::$server->get(IUserManager::class)->get(self::CAROL));

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Group list');
		$pid = (int)$playlist['id'];
		$this->shares->upsertShare(self::OWNER, $pid, 'group', self::GROUP, 1);

		// Current member sees it.
		$this->assertSame(1, $this->shares->effectivePermission(self::CAROL, $pid));
		$read = $this->playlists->getPlaylist(self::CAROL, $pid);
		$this->assertTrue($read['shared']);

		// Remove the member → access gone on the NEXT request, no job.
		$group->removeUser(\OC::$server->get(IUserManager::class)->get(self::CAROL));
		$this->assertSame(0, $this->shares->effectivePermission(self::CAROL, $pid));
		try {
			$this->playlists->getPlaylist(self::CAROL, $pid);
			$this->fail('removed member must lose access');
		} catch (NotFoundException) {
			$this->addToAssertionCount(1);
		}
	}

	public function testEffectivePermissionIsMaxOfUserAndGroupGrants(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::BOB, self::PASSWORD);

		/** @var IGroupManager $gm */
		$gm = \OC::$server->get(IGroupManager::class);
		$group = $gm->createGroup(self::GROUP);
		$group->addUser(\OC::$server->get(IUserManager::class)->get(self::BOB));

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Max perm');
		$pid = (int)$playlist['id'];
		$this->shares->upsertShare(self::OWNER, $pid, 'user', self::BOB, 1);  // read direct
		$this->shares->upsertShare(self::OWNER, $pid, 'group', self::GROUP, 2); // edit via group

		$this->assertSame(2, $this->shares->effectivePermission(self::BOB, $pid));
	}

	// ── Upsert idempotency, caps, validation ──────────────────────────────

	public function testUpsertIsIdempotentAndUpdatesPermission(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::BOB, self::PASSWORD);

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Upsert');
		$pid = (int)$playlist['id'];

		$first = $this->shares->upsertShare(self::OWNER, $pid, 'user', self::BOB, 1);
		$second = $this->shares->upsertShare(self::OWNER, $pid, 'user', self::BOB, 2);

		$this->assertSame($first['id'], $second['id']);
		$this->assertSame(2, $second['permission']);
		$this->assertSame(1, $this->shareCount($pid));
	}

	public function testValidationRejectsBadTypePermissionPrincipalAndSelf(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Validate');
		$pid = (int)$playlist['id'];

		$cases = [
			['team', 'x', 1],                    // bad share type
			['user', 'ac_sh_bob', 3],            // permission outside 1|2
			['user', 'ac_sh_bob', 0],
			['user', 'ghost_user_xyz', 1],       // nonexistent user
			['group', 'ghost_group_xyz', 1],     // nonexistent group
			['user', self::OWNER, 1],            // self-share
			['user', '', 1],                     // empty recipient
		];
		foreach ($cases as [$type, $with, $perm]) {
			try {
				$this->shares->upsertShare(self::OWNER, $pid, $type, $with, $perm);
				$this->fail("case $type/$with/$perm must be rejected");
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
		$this->assertSame(0, $this->shareCount($pid));
	}

	public function testShareCapAtFiftyPerPlaylist(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::EXTRA, self::PASSWORD);

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Capped');
		$pid = (int)$playlist['id'];

		// Seed 50 share rows directly (principal validation is bypassed for
		// fixtures; the cap counts rows, not resolvable principals).
		$now = time();
		for ($i = 0; $i < 50; $i++) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ac_playlist_shares')->values([
				'playlist_id' => $qb->createNamedParameter($pid, \PDO::PARAM_INT),
				'share_type' => $qb->createNamedParameter('user'),
				'share_with' => $qb->createNamedParameter('ac_seed_' . $i),
				'permission' => $qb->createNamedParameter(1, \PDO::PARAM_INT),
				'shared_by' => $qb->createNamedParameter(self::OWNER),
				'created_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
			]);
			$qb->executeStatement();
		}
		$this->assertSame(50, $this->shareCount($pid));

		try {
			$this->shares->upsertShare(self::OWNER, $pid, 'user', self::EXTRA, 1);
			$this->fail('51st share must be refused');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('Share limit reached for this playlist.', $e->getMessage());
		}
	}

	public function testShareListPaginatesAt25WithoutDuplicates(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Paged');
		$pid = (int)$playlist['id'];

		$now = time();
		for ($i = 0; $i < 50; $i++) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ac_playlist_shares')->values([
				'playlist_id' => $qb->createNamedParameter($pid, \PDO::PARAM_INT),
				'share_type' => $qb->createNamedParameter('user'),
				'share_with' => $qb->createNamedParameter('ac_page_' . $i),
				'permission' => $qb->createNamedParameter(1, \PDO::PARAM_INT),
				'shared_by' => $qb->createNamedParameter(self::OWNER),
				'created_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
			]);
			$qb->executeStatement();
		}

		$page1 = $this->shares->listShares(self::OWNER, $pid, 1, 25);
		$page2 = $this->shares->listShares(self::OWNER, $pid, 2, 25);

		$this->assertSame(50, $page1['total']);
		$this->assertCount(25, $page1['shares']);
		$this->assertCount(25, $page2['shares']);

		$ids = array_merge(
			array_map(static fn (array $s): int => (int)$s['id'], $page1['shares']),
			array_map(static fn (array $s): int => (int)$s['id'], $page2['shares']),
		);
		$this->assertSame(50, count(array_unique($ids)), 'paginated share list must not duplicate rows');
	}

	// ── IN-05-AC-5: uniform 404 ───────────────────────────────────────────

	public function testMissingAndForeignPlaylistThrowIdenticalNotFound(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::BOB, self::PASSWORD);

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Private');
		$pid = (int)$playlist['id'];

		foreach (['getPlaylist', 'listShares', 'upsertShare', 'deleteShare', 'updateSharePermission'] as $method) {
			foreach ([$pid, 999999] as $target) {
				try {
					match ($method) {
						'getPlaylist' => $this->playlists->getPlaylist(self::BOB, $target),
						'listShares' => $this->shares->listShares(self::BOB, $target),
						'upsertShare' => $this->shares->upsertShare(self::BOB, $target, 'user', self::CAROL, 1),
						'deleteShare' => $this->shares->deleteShare(self::BOB, $target, 1),
						'updateSharePermission' => $this->shares->updateSharePermission(self::BOB, $target, 1, 2),
					};
					$this->fail("$method on target $target must 404");
				} catch (NotFoundException $e) {
					// Identical exception class + identical (empty) message —
					// ApiController maps both to the same JSON body.
					$this->assertSame('', $e->getMessage());
				}
			}
		}
	}

	// ── Revocation is immediate ───────────────────────────────────────────

	public function testRevokedShareDisappearsOnNextRequest(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::BOB, self::PASSWORD);

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Revocable');
		$pid = (int)$playlist['id'];
		$share = $this->shares->upsertShare(self::OWNER, $pid, 'user', self::BOB, 1);
		$this->assertSame(1, $this->shares->effectivePermission(self::BOB, $pid));

		$this->shares->deleteShare(self::OWNER, $pid, (int)$share['id']);

		$this->assertSame(0, $this->shares->effectivePermission(self::BOB, $pid));
		try {
			$this->playlists->getPlaylist(self::BOB, $pid);
			$this->fail('revoked share must lose access');
		} catch (NotFoundException) {
			$this->addToAssertionCount(1);
		}
	}

	// ── Playlist delete cascades shares ───────────────────────────────────

	public function testPlaylistDeleteCascadesShareRows(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::BOB, self::PASSWORD);

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Cascade');
		$pid = (int)$playlist['id'];
		$this->shares->upsertShare(self::OWNER, $pid, 'user', self::BOB, 1);
		$this->assertSame(1, $this->shareCount($pid));

		$this->playlists->deletePlaylist(self::OWNER, $pid);
		$this->assertSame(0, $this->shareCount($pid));
	}

	// ── IN-05-AC-4: lifecycle purge ───────────────────────────────────────

	public function testDeletedUserPurgesSharesInBothDirections(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::BOB, self::PASSWORD);
		IntegrationTestUsers::create(self::EXTRA, self::PASSWORD);

		$ownerPlaylist = $this->playlists->createPlaylist(self::OWNER, 'Bye bob');
		$bobPlaylist = $this->playlists->createPlaylist(self::BOB, 'Bye owner');

		$this->shares->upsertShare(self::OWNER, (int)$ownerPlaylist['id'], 'user', self::BOB, 1);
		$this->shares->upsertShare(self::BOB, (int)$bobPlaylist['id'], 'user', self::EXTRA, 2);

		$this->assertSame(1, $this->shareCount((int)$ownerPlaylist['id']));
		$this->assertSame(1, $this->shareCount((int)$bobPlaylist['id']));

		// Real deletion → real UserDeletedEvent → listener purges.
		\OC::$server->get(IUserManager::class)->get(self::BOB)?->delete();

		$this->assertSame(0, $this->shareCount((int)$ownerPlaylist['id']), 'recipient share row must be purged');
		$this->assertSame(0, $this->shareCount((int)$bobPlaylist['id']), 'grantor share row must be purged');
		$this->assertSame([], $this->shareRowsFor(self::BOB));
	}

	public function testDeletedGroupPurgesGroupShares(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);

		/** @var IGroupManager $gm */
		$gm = \OC::$server->get(IGroupManager::class);
		$group = $gm->createGroup(self::GROUP);

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Group gone');
		$pid = (int)$playlist['id'];
		$this->shares->upsertShare(self::OWNER, $pid, 'group', self::GROUP, 1);
		$this->assertSame(1, $this->shareCount($pid));

		$group->delete(); // real GroupDeletedEvent → listener purges

		$this->assertSame(0, $this->shareCount($pid));
		$this->assertSame([], $this->shareRowsFor(self::GROUP));
	}

	// ── IN-04-AC-3: share → notification row in oc_notifications ─────────

	public function testShareCreatesRecipientNotificationOnce(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);
		IntegrationTestUsers::create(self::BOB, self::PASSWORD);

		$playlist = $this->playlists->createPlaylist(self::OWNER, 'Notify me');
		$pid = (int)$playlist['id'];

		$this->shares->upsertShare(self::OWNER, $pid, 'user', self::BOB, 1);
		$this->assertSame(1, $this->notificationCount(self::BOB, $pid));

		// Idempotent re-share within 24 h → dedupe, still exactly one.
		$this->shares->upsertShare(self::OWNER, $pid, 'user', self::BOB, 2);
		$this->assertSame(1, $this->notificationCount(self::BOB, $pid));
	}

	private function minimalMp3Bytes(): string
	{
		return "ID3\x03\x00\x00\x00\x00\x00\x00"
			. "\xFF\xFB\x90\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";
	}
}
