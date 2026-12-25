<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Service;

use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Exception\ValidationException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * IN-05 / BE-07: playlist shares (users and groups).
 *
 * Table `ac_playlist_shares` (BE-01): id, playlist_id, share_type
 * ('user'|'group'), share_with, permission (1 read | 2 edit), shared_by,
 * created_at. Unique (playlist_id, share_type, share_with); recipient index
 * (share_with, share_type).
 *
 * Security contract:
 *  - Only the playlist owner manages shares; anything else is a uniform
 *    NotFoundException (same body as a missing playlist — no existence oracle).
 *  - Recipient effective permission = max(direct user shares, group shares)
 *    resolved LIVE via IGroupManager (a removed member loses access on the
 *    next request, no job needed).
 *  - Principal validation before write (NN-27): the target must exist with
 *    the stated type; share-to-self is rejected; ids are never echoed back.
 *  - Idempotent upsert on the unique key; ≤ {@see MAX_SHARES_PER_PLAYLIST}
 *    shares per playlist.
 */
class PlaylistShareService
{
	public const TYPE_USER = 'user';
	public const TYPE_GROUP = 'group';
	public const TYPES = [self::TYPE_USER, self::TYPE_GROUP];

	public const PERMISSION_READ = 1;
	public const PERMISSION_EDIT = 2;
	public const PERMISSIONS = [self::PERMISSION_READ, self::PERMISSION_EDIT];

	public const MAX_SHARES_PER_PLAYLIST = 50;
	public const DEFAULT_PAGE_SIZE = 25;
	public const MAX_PAGE_SIZE = 50;

	public function __construct(
		private IDBConnection $db,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private ITimeFactory $timeFactory,
		private ShareNotificationService $notifications,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Owner-only share listing, paginated (IN-05-AC-6).
	 *
	 * @return array{shares: list<array<string, mixed>>, total: int, page: int, limit: int}
	 */
	public function listShares(string $ownerId, int $playlistId, int $page = 1, int $limit = self::DEFAULT_PAGE_SIZE): array
	{
		$this->assertOwned($ownerId, $playlistId);

		$page = max(1, $page);
		$limit = min(max(1, $limit), self::MAX_PAGE_SIZE);

		$countQb = $this->db->getQueryBuilder();
		$countQb->select($countQb->func()->count('id', 'c'))
			->from('ac_playlist_shares')
			->where($countQb->expr()->eq('playlist_id', $countQb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$total = (int)$countQb->executeQuery()->fetchOne();

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('ac_playlist_shares')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit)
			->setFirstResult(($page - 1) * $limit);
		$result = $qb->executeQuery();
		$shares = [];
		while ($row = $result->fetch()) {
			$shares[] = $this->formatShare($row);
		}
		$result->closeCursor();

		return ['shares' => $shares, 'total' => $total, 'page' => $page, 'limit' => $limit];
	}

	/**
	 * Create or update a share (idempotent upsert on the unique principal key).
	 *
	 * @return array<string, mixed> the share row
	 */
	public function upsertShare(string $ownerId, int $playlistId, string $shareType, string $shareWith, int $permission): array
	{
		$playlist = $this->assertOwned($ownerId, $playlistId);
		$shareType = $this->normalizeShareType($shareType);
		$shareWith = trim($shareWith);
		$permission = $this->normalizePermission($permission);
		$this->assertPrincipal($shareType, $shareWith, $ownerId);

		$existing = $this->findShare($playlistId, $shareType, $shareWith);
		if ($existing === null && $this->countShares($playlistId) >= self::MAX_SHARES_PER_PLAYLIST) {
			// Keep the message free of raw input (TH-05).
			throw new ValidationException('Share limit reached for this playlist.');
		}

		if ($existing === null) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ac_playlist_shares')->values([
				'playlist_id' => $qb->createNamedParameter($playlistId, \PDO::PARAM_INT),
				'share_type' => $qb->createNamedParameter($shareType),
				'share_with' => $qb->createNamedParameter($shareWith),
				'permission' => $qb->createNamedParameter($permission, \PDO::PARAM_INT),
				'shared_by' => $qb->createNamedParameter($ownerId),
				'created_at' => $qb->createNamedParameter($this->timeFactory->getTime(), \PDO::PARAM_INT),
			]);
			try {
				$qb->executeStatement();
			} catch (DBException $e) {
				// Concurrent create raced the unique key → treat as upsert.
				if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				$this->updateSharePermissionByKey($playlistId, $shareType, $shareWith, $permission);
			}
		} else {
			$this->updateSharePermissionByKey($playlistId, $shareType, $shareWith, $permission);
		}

		$row = $this->findShare($playlistId, $shareType, $shareWith);
		if ($row === null) {
			throw new \RuntimeException('Share row missing after upsert.');
		}

		$this->notifyRecipients($shareType, $shareWith, $playlistId, (string)$playlist['name'], $ownerId, $permission);

		return $this->formatShare($row);
	}

	/**
	 * Change an existing share's permission (owner only).
	 *
	 * @return array<string, mixed> the share row
	 */
	public function updateSharePermission(string $ownerId, int $playlistId, int $shareId, int $permission): array
	{
		$playlist = $this->assertOwned($ownerId, $playlistId);
		$permission = $this->normalizePermission($permission);
		$row = $this->assertShareBelongsToPlaylist($playlistId, $shareId);

		$qb = $this->db->getQueryBuilder();
		$qb->update('ac_playlist_shares')
			->set('permission', $qb->createNamedParameter($permission, \PDO::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($shareId, \PDO::PARAM_INT)));
		$qb->executeStatement();

		$this->notifyRecipients(
			(string)$row['share_type'],
			(string)$row['share_with'],
			$playlistId,
			(string)$playlist['name'],
			$ownerId,
			$permission,
		);

		$updated = $this->findShare($playlistId, (string)$row['share_type'], (string)$row['share_with']);
		if ($updated === null) {
			throw new \RuntimeException('Share row missing after update.');
		}
		return $this->formatShare($updated);
	}

	/**
	 * Revoke a share (owner only). Revocation is effective immediately because
	 * effective permission is resolved live per request.
	 */
	public function deleteShare(string $ownerId, int $playlistId, int $shareId): void
	{
		$this->assertOwned($ownerId, $playlistId);
		$this->assertShareBelongsToPlaylist($playlistId, $shareId);

		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_playlist_shares')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($shareId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Effective share permission for a NON-OWNER: max over direct user shares
	 * and group shares with live membership (IN-05-AC-3).
	 *
	 * @return int 0 (no access) | {@see PERMISSION_READ} | {@see PERMISSION_EDIT}
	 */
	public function effectivePermission(string $userId, int $playlistId): int
	{
		$max = 0;

		$qb = $this->db->getQueryBuilder();
		$qb->select('permission')
			->from('ac_playlist_shares')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter(self::TYPE_USER)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$max = max($max, (int)$row['permission']);
		}
		$result->closeCursor();

		$groupIds = $this->groupIdsOf($userId);
		if ($groupIds !== []) {
			$gq = $this->db->getQueryBuilder();
			$gq->select('permission')
				->from('ac_playlist_shares')
				->where($gq->expr()->eq('playlist_id', $gq->createNamedParameter($playlistId, \PDO::PARAM_INT)))
				->andWhere($gq->expr()->eq('share_type', $gq->createNamedParameter(self::TYPE_GROUP)))
				->andWhere($gq->expr()->in('share_with', $gq->createNamedParameter($groupIds, IQueryBuilder::PARAM_STR_ARRAY)));
			$gresult = $gq->executeQuery();
			while ($row = $gresult->fetch()) {
				$max = max($max, (int)$row['permission']);
			}
			$gresult->closeCursor();
		}

		return min($max, self::PERMISSION_EDIT);
	}

	/**
	 * All playlists currently shared with this user (user + group shares,
	 * live membership) mapped to their effective permission.
	 *
	 * @return array<int, int> playlist_id → permission
	 */
	public function sharedPlaylistPermissionMap(string $userId): array
	{
		$map = [];

		$qb = $this->db->getQueryBuilder();
		$qb->select('playlist_id', 'permission')
			->from('ac_playlist_shares')
			->where($qb->expr()->eq('share_type', $qb->createNamedParameter(self::TYPE_USER)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$pid = (int)$row['playlist_id'];
			$map[$pid] = max($map[$pid] ?? 0, (int)$row['permission']);
		}
		$result->closeCursor();

		$groupIds = $this->groupIdsOf($userId);
		if ($groupIds !== []) {
			$gq = $this->db->getQueryBuilder();
			$gq->select('playlist_id', 'permission')
				->from('ac_playlist_shares')
				->where($gq->expr()->eq('share_type', $gq->createNamedParameter(self::TYPE_GROUP)))
				->andWhere($gq->expr()->in('share_with', $gq->createNamedParameter($groupIds, IQueryBuilder::PARAM_STR_ARRAY)));
			$gresult = $gq->executeQuery();
			while ($row = $gresult->fetch()) {
				$pid = (int)$row['playlist_id'];
				$map[$pid] = max($map[$pid] ?? 0, (int)$row['permission']);
			}
			$gresult->closeCursor();
		}

		return $map;
	}

	/**
	 * UserDeletedListener hook: drop every share row the user is party to —
	 * as recipient (user shares), as grantor (shared_by), and on playlists
	 * the user owns (belt & braces: those playlists are purged too, but the
	 * share rows must not outlive them).
	 */
	public function purgeForUser(string $userId): void
	{
		if ($userId === '') {
			return;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_playlist_shares')
			->where($qb->expr()->eq('share_type', $qb->createNamedParameter(self::TYPE_USER)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($userId)));
		$qb->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_playlist_shares')
			->where($qb->expr()->eq('shared_by', $qb->createNamedParameter($userId)));
		$qb->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ac_playlists')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$playlistIds = [];
		while ($row = $result->fetch()) {
			$playlistIds[] = (int)$row['id'];
		}
		$result->closeCursor();
		if ($playlistIds !== []) {
			$dq = $this->db->getQueryBuilder();
			$dq->delete('ac_playlist_shares')
				->where($dq->expr()->in('playlist_id', $dq->createNamedParameter($playlistIds, IQueryBuilder::PARAM_INT_ARRAY)));
			$dq->executeStatement();
		}
	}

	/**
	 * GroupDeletedListener hook: drop all shares referencing the group.
	 */
	public function purgeForGroup(string $gid): void
	{
		if ($gid === '') {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_playlist_shares')
			->where($qb->expr()->eq('share_type', $qb->createNamedParameter(self::TYPE_GROUP)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($gid)));
		$qb->executeStatement();
	}

	/**
	 * Cascade: called by PlaylistService::deletePlaylist inside its
	 * transaction so shares never outlive their playlist.
	 */
	public function deleteSharesForPlaylist(int $playlistId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_playlist_shares')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	// ── internals ────────────────────────────────────────────────────────

	/**
	 * Ownership gate. Throws the SAME NotFoundException for a missing playlist
	 * and for one owned by somebody else — uniform 404 (NN-16 / TH-11).
	 *
	 * @return array<string, mixed> the ac_playlists row
	 */
	private function assertOwned(string $ownerId, int $playlistId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ac_playlists')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($ownerId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @return array<string, mixed> */
	private function assertShareBelongsToPlaylist(int $playlistId, int $shareId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ac_playlist_shares')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($shareId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			// Same 404 as an invisible playlist — a share id on a foreign or
			// missing playlist is indistinguishable from a wrong guess.
			throw new NotFoundException();
		}
		return $row;
	}

	private function normalizeShareType(string $shareType): string
	{
		$shareType = strtolower(trim($shareType));
		if (!in_array($shareType, self::TYPES, true)) {
			throw new ValidationException('Choose a valid share type.', 0, null, ['shareType' => 'Choose a valid share type.']);
		}
		return $shareType;
	}

	private function normalizePermission(int $permission): int
	{
		if (!in_array($permission, self::PERMISSIONS, true)) {
			throw new ValidationException('Choose a valid permission.', 0, null, ['permission' => 'Choose a valid permission.']);
		}
		return $permission;
	}

	/**
	 * NN-27 / TH-05: the principal must exist with the stated type; the
	 * owner cannot share a playlist with themselves. Error messages never
	 * echo the supplied id (no enumeration oracle).
	 */
	private function assertPrincipal(string $shareType, string $shareWith, string $ownerId): void
	{
		if ($shareWith === '' || mb_strlen($shareWith) > 64) {
			throw new ValidationException('Pick a person or group that exists.', 0, null, ['shareWith' => 'Pick a person or group that exists.']);
		}
		if ($shareType === self::TYPE_USER) {
			if ($shareWith === $ownerId) {
				throw new ValidationException('You cannot share a playlist with yourself.', 0, null, ['shareWith' => 'You cannot share a playlist with yourself.']);
			}
			if (!$this->userManager->userExists($shareWith)) {
				throw new ValidationException('Pick a person or group that exists.', 0, null, ['shareWith' => 'Pick a person or group that exists.']);
			}
			return;
		}
		if (!$this->groupManager->groupExists($shareWith)) {
			throw new ValidationException('Pick a person or group that exists.', 0, null, ['shareWith' => 'Pick a person or group that exists.']);
		}
	}

	/** @return array<string, mixed>|null */
	private function findShare(int $playlistId, string $shareType, string $shareWith): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ac_playlist_shares')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter($shareType)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($shareWith)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	private function updateSharePermissionByKey(int $playlistId, string $shareType, string $shareWith, int $permission): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update('ac_playlist_shares')
			->set('permission', $qb->createNamedParameter($permission, \PDO::PARAM_INT))
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter($shareType)))
			->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($shareWith)));
		$qb->executeStatement();
	}

	private function countShares(int $playlistId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'c'))
			->from('ac_playlist_shares')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** @return list<string> */
	private function groupIdsOf(string $userId): array
	{
		try {
			$user = $this->userManager->get($userId);
			if ($user === null) {
				return [];
			}
			return array_values($this->groupManager->getUserGroupIds($user));
		} catch (\Throwable $e) {
			// Fail closed: a membership lookup failure must not grant access.
			$this->logger->error('AudioCheck group-membership lookup failed (fail-closed)', ['exception' => $e]);
			return [];
		}
	}

	private function notifyRecipients(string $shareType, string $shareWith, int $playlistId, string $playlistName, string $ownerId, int $permission): void
	{
		if ($shareType === self::TYPE_USER) {
			$this->notifications->notifyPlaylistSharedWithUser($shareWith, $playlistId, $playlistName, $ownerId, $permission);
			return;
		}
		$this->notifications->notifyPlaylistSharedWithGroup($shareWith, $playlistId, $playlistName, $ownerId, $permission);
	}

	/** @param array<string, mixed> $row @return array<string, mixed> */
	private function formatShare(array $row): array
	{
		$type = (string)$row['share_type'];
		$with = (string)$row['share_with'];
		$displayName = null;
		try {
			$displayName = $type === self::TYPE_USER
				? $this->userManager->getDisplayName($with)
				: $this->groupManager->get($with)?->getDisplayName();
		} catch (\Throwable) {
			$displayName = null;
		}

		return [
			'id' => (int)$row['id'],
			'playlistId' => (int)$row['playlist_id'],
			'shareType' => $type,
			'shareWith' => $with,
			'shareWithDisplayName' => $displayName !== null && $displayName !== '' ? $displayName : $with,
			'permission' => (int)$row['permission'],
			'sharedBy' => (string)$row['shared_by'],
			'createdAt' => (int)$row['created_at'],
		];
	}
}
