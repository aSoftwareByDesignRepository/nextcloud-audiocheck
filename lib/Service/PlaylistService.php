<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Service;

use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Exception\ValidationException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\IDBConnection;

class PlaylistService
{
	public function __construct(
		private IDBConnection $db,
		private FileAccessService $fileAccess,
		private LibraryService $library,
		private PlaybackStateService $playback,
		private ITimeFactory $timeFactory,
		// Optional for BC with the pre-sharing container wiring; when null the
		// app behaves exactly as before sharing existed (owner-only playlists).
		private ?PlaylistShareService $shares = null,
	) {
	}

	/**
	 * Owned + shared-with-me playlists (IN-05). Every entry carries
	 * `owner` (owner uid), `permission` (1 read | 2 edit; owners get 2) and
	 * `shared` (true when the row is reachable only via a share).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listPlaylists(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ac_playlists')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('is_pinned', 'DESC')
			->addOrderBy('name', 'ASC');
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$summary = $this->formatPlaylistSummary($row);
			$summary['trackCount'] = $this->countItems((int)$row['id']);
			$rows[] = $summary;
		}
		$result->closeCursor();
		foreach ($this->listSharedWithMe($userId) as $shared) {
			$rows[] = $shared;
		}
		return $rows;
	}

	/**
	 * Playlists shared TO this user (direct user shares + live group shares).
	 * Recipients see them under "Shared with me"; revocations and group
	 * removals take effect on the next request because membership is
	 * resolved per call (IN-05-AC-3/AC-4).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listSharedWithMe(string $userId): array
	{
		$shares = $this->shareService();
		if ($shares === null) {
			return [];
		}
		$map = $shares->sharedPlaylistPermissionMap($userId);
		if ($map === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ac_playlists')
			->where($qb->expr()->in('id', $qb->createNamedParameter(array_keys($map), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('name', 'ASC');
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$pid = (int)$row['id'];
			$summary = $this->formatPlaylistSummary($row);
			$summary['trackCount'] = $this->countItems($pid);
			$summary['owner'] = (string)$row['user_id'];
			$summary['permission'] = min((int)$map[$pid], PlaylistShareService::PERMISSION_EDIT);
			$summary['shared'] = true;
			$rows[] = $summary;
		}
		$result->closeCursor();
		return $rows;
	}

	public function createPlaylist(string $userId, string $name, bool $pinned = false): array
	{
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 255) {
			throw new ValidationException('Invalid playlist name.');
		}
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ac_playlists')
			->values([
				'user_id' => $qb->createNamedParameter($userId),
				'name' => $qb->createNamedParameter($name),
				'kind' => $qb->createNamedParameter('manual'),
				'is_pinned' => $qb->createNamedParameter($pinned ? 1 : 0, \PDO::PARAM_INT),
				'default_speed' => $qb->createNamedParameter(100, \PDO::PARAM_INT),
				'created_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
			]);
		try {
			$qb->executeStatement();
		} catch (DBException $e) {
			// Only a (user_id, name) unique violation means a duplicate name;
			// anything else is a genuine server error and must surface as one.
			if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ValidationException('Playlist name already exists.');
			}
			throw $e;
		}
		$id = (int)$this->db->lastInsertId('ac_playlists');
		return $this->getPlaylist($userId, $id);
	}

	public function getPlaylist(string $userId, int $playlistId): array
	{
		$access = $this->resolvePlaylistAccess($userId, $playlistId, false, PlaylistShareService::PERMISSION_READ);
		$row = $access['row'];
		$playlist = $this->formatPlaylistSummary($row);
		$playlist['permission'] = $access['permission'];
		$playlist['shared'] = $access['shared'];
		// Item metadata comes from the OWNER's catalog; per-item titles stay
		// gated on the requester's own file access inside listItems.
		$playlist['items'] = $this->listItems($userId, $playlistId, (string)$row['user_id']);
		return $playlist;
	}

	public function updatePlaylist(string $userId, int $playlistId, array $payload): array
	{
		$this->assertPlaylistOwned($userId, $playlistId);
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('ac_playlists')->set('updated_at', $qb->createNamedParameter($now, \PDO::PARAM_INT));

		if (isset($payload['name'])) {
			$name = trim((string)$payload['name']);
			if ($name === '' || mb_strlen($name) > 255) {
				throw new ValidationException('Invalid playlist name.');
			}
			$qb->set('name', $qb->createNamedParameter($name));
		}
		if (isset($payload['isPinned'])) {
			$qb->set('is_pinned', $qb->createNamedParameter($payload['isPinned'] ? 1 : 0, \PDO::PARAM_INT));
		}
		if (isset($payload['defaultSpeed'])) {
			$qb->set('default_speed', $qb->createNamedParameter($this->playback->clampSpeed((int)$payload['defaultSpeed']), \PDO::PARAM_INT));
		}

		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		try {
			$qb->executeStatement();
		} catch (DBException $e) {
			if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ValidationException('Playlist name already exists.');
			}
			throw $e;
		}
		return $this->getPlaylist($userId, $playlistId);
	}

	public function deletePlaylist(string $userId, int $playlistId): void
	{
		$this->assertPlaylistOwned($userId, $playlistId);
		$this->db->beginTransaction();
		try {
			$dq = $this->db->getQueryBuilder();
			$dq->delete('ac_playlist_items')->where($dq->expr()->eq('playlist_id', $dq->createNamedParameter($playlistId, \PDO::PARAM_INT)));
			$dq->executeStatement();
			// Shares must never outlive their playlist (IN-05 lifecycle).
			$dq = $this->db->getQueryBuilder();
			$dq->delete('ac_playlist_shares')->where($dq->expr()->eq('playlist_id', $dq->createNamedParameter($playlistId, \PDO::PARAM_INT)));
			$dq->executeStatement();
			$qb = $this->db->getQueryBuilder();
			$qb->delete('ac_playlists')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
			$qb->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	public function addItem(string $userId, int $playlistId, int $fileId): array
	{
		$this->resolvePlaylistAccess($userId, $playlistId, false, PlaylistShareService::PERMISSION_EDIT);
		$this->fileAccess->resolveReadableFile($userId, $fileId);

		$maxOrder = $this->maxSortOrder($playlistId);
		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ac_playlist_items')
			->values([
				'playlist_id' => $qb->createNamedParameter($playlistId, \PDO::PARAM_INT),
				'file_id' => $qb->createNamedParameter($fileId, \PDO::PARAM_INT),
				'sort_order' => $qb->createNamedParameter($maxOrder + 1, \PDO::PARAM_INT),
				'added_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
			]);
		try {
			$qb->executeStatement();
		} catch (DBException $e) {
			if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ValidationException('Track already in playlist.');
			}
			throw $e;
		}

		$uq = $this->db->getQueryBuilder();
		$uq->update('ac_playlists')
			->set('updated_at', $uq->createNamedParameter($now, \PDO::PARAM_INT))
			->where($uq->expr()->eq('id', $uq->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$uq->executeStatement();

		return $this->getPlaylist($userId, $playlistId);
	}

	/**
	 * @param list<int> $itemIds
	 * @param string $uiSort value persisted to ac_playlists.ui_sort inside the
	 *                       same transaction ('manual' for user-driven reorders).
	 */
	public function reorderItems(string $userId, int $playlistId, array $itemIds, string $uiSort = 'manual'): array
	{
		$this->resolvePlaylistAccess($userId, $playlistId, false, PlaylistShareService::PERMISSION_EDIT);
		$existingIds = $this->listItemIdsForPlaylist($playlistId);
		$requested = array_values(array_filter(array_map('intval', $itemIds), static fn (int $id): bool => $id > 0));
		// Must be an exact permutation: count+membership alone admits
		// duplicates like [a,a,b,b] which would silently corrupt sort_order.
		if (count($requested) !== count($existingIds)
			|| count($requested) !== count(array_unique($requested))) {
			throw new ValidationException('Invalid item order.');
		}
		$existingSet = array_flip($existingIds);
		foreach ($requested as $itemId) {
			if (!isset($existingSet[$itemId])) {
				throw new ValidationException('Invalid item order.');
			}
		}
		$order = 0;
		$now = $this->timeFactory->getTime();
		$this->db->beginTransaction();
		try {
			foreach ($requested as $itemId) {
				$qb = $this->db->getQueryBuilder();
				$qb->update('ac_playlist_items')
					->set('sort_order', $qb->createNamedParameter($order, \PDO::PARAM_INT))
					->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, \PDO::PARAM_INT)))
					->andWhere($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
				$qb->executeStatement();
				$order++;
			}
			$uq = $this->db->getQueryBuilder();
			$uq->update('ac_playlists')
				->set('updated_at', $uq->createNamedParameter($now, \PDO::PARAM_INT))
				->set('ui_sort', $uq->createNamedParameter($uiSort))
				// No user_id filter: edit recipients are already authorized by
				// resolvePlaylistAccess and their reorder must bump updated_at.
				->where($uq->expr()->eq('id', $uq->createNamedParameter($playlistId, \PDO::PARAM_INT)));
			$uq->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $this->getPlaylist($userId, $playlistId);
	}

	/** Allowed values for ac_playlists.ui_sort / the items/sort endpoint. */
	public const SORT_MODES = ['manual', 'name', 'name_desc', 'track', 'track_desc'];

	/**
	 * Re-sort an existing playlist by a named strategy, persist the resulting
	 * order via {@see reorderItems} and remember the chosen mode in ui_sort so
	 * every surface shows one canonical order and the playlist keeps "its"
	 * order. 'manual' only marks the current order as user-arranged.
	 *
	 * @param string $mode one of {@see SORT_MODES}
	 */
	public function sortItems(string $userId, int $playlistId, string $mode): array
	{
		$access = $this->resolvePlaylistAccess($userId, $playlistId, false, PlaylistShareService::PERMISSION_EDIT);
		$mode = trim($mode);
		if (!in_array($mode, self::SORT_MODES, true)) {
			throw new ValidationException('Invalid sort mode.');
		}
		if ($mode === 'manual') {
			$this->setUiSort($playlistId, 'manual');
			return $this->getPlaylist($userId, $playlistId);
		}
		$items = $this->listItemsWithMeta($playlistId, (string)$access['row']['user_id']);
		if (count($items) < 2) {
			$this->setUiSort($playlistId, $mode);
			return $this->getPlaylist($userId, $playlistId);
		}
		$byTrack = str_starts_with($mode, 'track');
		$desc = str_ends_with($mode, '_desc');
		usort($items, static function (array $a, array $b) use ($byTrack, $desc): int {
			$cmp = 0;
			if ($byTrack) {
				$cmp = ($a['disc_no'] ?? null) <=> ($b['disc_no'] ?? null);
				if ($cmp === 0) {
					$ta = $a['track_no'] ?? null;
					$tb = $b['track_no'] ?? null;
					if ($ta !== null && $tb !== null && $ta !== $tb) {
						$cmp = $ta <=> $tb;
					} elseif ($ta !== null xor $tb !== null) {
						$cmp = $ta !== null ? -1 : 1;
					}
				}
			}
			if ($cmp === 0) {
				$cmp = \OCA\AudioCheck\Util\NaturalSort::compare(
					(string)($a['title'] ?? '') !== '' ? (string)$a['title'] : (string)($a['file_name'] ?? ''),
					(string)($b['title'] ?? '') !== '' ? (string)$b['title'] : (string)($b['file_name'] ?? ''),
				);
				if ($cmp === 0) {
					$cmp = (int)$a['id'] <=> (int)$b['id'];
				}
			}
			return $desc ? -$cmp : $cmp;
		});
		return $this->reorderItems(
			$userId,
			$playlistId,
			array_map(static fn (array $item): int => (int)$item['id'], $items),
			$mode,
		);
	}

	private function setUiSort(int $playlistId, string $mode): void
	{
		$uq = $this->db->getQueryBuilder();
		$uq->update('ac_playlists')
			->set('ui_sort', $uq->createNamedParameter($mode))
			->where($uq->expr()->eq('id', $uq->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$uq->executeStatement();
	}

	/** @return list<array<string,mixed>> Items with sort metadata (id, title, file_name, track_no, disc_no). */
	private function listItemsWithMeta(int $playlistId, string $catalogUserId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('pi.id', 'pi.file_id', 'm.title', 'm.track_no', 'm.disc_no')
			->selectAlias('t.file_name', 'file_name')
			->from('ac_playlist_items', 'pi')
			->innerJoin('pi', 'ac_tracks', 't', $qb->expr()->andX(
				$qb->expr()->eq('t.file_id', 'pi.file_id'),
				$qb->expr()->eq('t.user_id', $qb->createNamedParameter($catalogUserId)),
			))
			->leftJoin('t', 'ac_file_meta', 'm', $qb->expr()->eq('t.meta_id', 'm.id'))
			->where($qb->expr()->eq('pi.playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->orderBy('pi.sort_order', 'ASC');
		$result = $qb->executeQuery();
		$items = [];
		while ($row = $result->fetch()) {
			$items[] = $row;
		}
		$result->closeCursor();
		return $items;
	}

	/** @return list<int> */
	private function listItemIdsForPlaylist(int $playlistId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ac_playlist_items')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->orderBy('sort_order', 'ASC');
		$result = $qb->executeQuery();
		$ids = [];
		while ($row = $result->fetch()) {
			$ids[] = (int)$row['id'];
		}
		$result->closeCursor();
		return $ids;
	}

	public function removeItem(string $userId, int $itemId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('pi.playlist_id', 'p.user_id')
			->from('ac_playlist_items', 'pi')
			->innerJoin('pi', 'ac_playlists', 'p', $qb->expr()->eq('pi.playlist_id', 'p.id'))
			->where($qb->expr()->eq('pi.id', $qb->createNamedParameter($itemId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		// Owner or edit recipient; anything else is a uniform 404 (NN-23).
		$this->resolvePlaylistAccess($userId, (int)$row['playlist_id'], false, PlaylistShareService::PERMISSION_EDIT);
		$dq = $this->db->getQueryBuilder();
		$dq->delete('ac_playlist_items')->where($dq->expr()->eq('id', $dq->createNamedParameter($itemId, \PDO::PARAM_INT)));
		$dq->executeStatement();
	}

	public function buildFromCollection(string $userId, string $name, string $collectionKey): array
	{
		$collection = $this->library->getCollection($userId, $collectionKey);
		$playlist = $this->createPlaylist($userId, $name);
		foreach ($collection['tracks'] as $track) {
			try {
				$this->addItem($userId, (int)$playlist['id'], (int)$track['fileId']);
			} catch (\Throwable) {
				continue;
			}
		}
		return $this->getPlaylist($userId, (int)$playlist['id']);
	}

	/**
	 * @param string $catalogUserId owner of the ac_tracks rows to join —
	 *                              shared playlists resolve item metadata
	 *                              against the owner's catalog while
	 *                              per-item visibility stays gated on the
	 *                              requester's own file access.
	 * @return list<array<string, mixed>>
	 */
	private function listItems(string $userId, int $playlistId, ?string $catalogUserId = null): array
	{
		$catalogUserId ??= $userId;
		$qb = $this->db->getQueryBuilder();
		$qb->select('pi.id', 'pi.file_id', 'pi.sort_order', 'm.title', 'm.artist', 'm.album', 'm.duration_ms', 'm.mimetype', 'm.kind', 'm.track_no', 'm.disc_no')
			->selectAlias('t.file_name', 'file_name')
			->from('ac_playlist_items', 'pi')
			->leftJoin('pi', 'ac_tracks', 't', $qb->expr()->andX(
				$qb->expr()->eq('t.user_id', $qb->createNamedParameter($catalogUserId)),
				$qb->expr()->eq('t.file_id', 'pi.file_id'),
			))
			->leftJoin('t', 'ac_file_meta', 'm', $qb->expr()->eq('t.meta_id', 'm.id'))
			->where($qb->expr()->eq('pi.playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->orderBy('pi.sort_order', 'ASC')
			->addOrderBy('pi.id', 'ASC');
		$result = $qb->executeQuery();
		$items = [];
		while ($row = $result->fetch()) {
			$fileId = (int)$row['file_id'];
			$accessible = $this->fileAccess->isFileAccessible($userId, $fileId);
			$mime = (string)($row['mimetype'] ?? '');
			$items[] = [
				'id' => (int)$row['id'],
				'fileId' => $fileId,
				'sortOrder' => (int)$row['sort_order'],
				'title' => $accessible ? (string)($row['title'] ?? '') : '',
				'fileName' => $accessible ? (string)($row['file_name'] ?? '') : '',
				'artist' => $accessible ? (string)($row['artist'] ?? '') : '',
				'album' => $accessible ? (string)($row['album'] ?? '') : '',
				'durationMs' => (int)($row['duration_ms'] ?? 0),
				'mimetype' => $mime,
				'kind' => (string)($row['kind'] ?? 'music'),
				'browserPlayable' => $mime === '' || $this->fileAccess->isLikelyBrowserPlayable($mime),
				'nativePlayable' => $mime === '' || $this->fileAccess->isLikelyNativeMobilePlayable($mime),
				'unavailable' => !$accessible,
				'trackNo' => $accessible && $row['track_no'] !== null ? (int)$row['track_no'] : null,
				'discNo' => $accessible && $row['disc_no'] !== null ? (int)$row['disc_no'] : null,
			];
		}
		$result->closeCursor();
		$map = $this->playback->getListenedMap($userId, array_map(static fn (array $item): int => (int)$item['fileId'], $items));
		foreach ($items as &$item) {
			$item['listened'] = $map[(int)$item['fileId']] ?? false;
		}
		unset($item);
		foreach ($items as &$item) {
			$item['favorite'] = $this->library->isFavorite((int)$item['fileId']);
		}
		unset($item);
		return $items;
	}

	private function countItems(int $playlistId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'c'))->from('ac_playlist_items')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['c'] ?? 0);
	}

	private function maxSortOrder(int $playlistId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->max('sort_order'), 'm')->from('ac_playlist_items')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['m'] ?? 0);
	}

	/** @return array<string, mixed> */
	private function assertPlaylistOwned(string $userId, int $playlistId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ac_playlists')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/**
	 * Uniform-404 access gate (IN-05 / NN-16 / NN-23): a playlist that is
	 * missing, foreign, or shared below the requested permission level all
	 * throw the same NotFoundException — the caller's identity is never
	 * distinguishable in the response.
	 *
	 * @return array{row: array<string, mixed>, permission: int, shared: bool}
	 */
	private function resolvePlaylistAccess(string $userId, int $playlistId, bool $requireOwner, int $minPermission): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ac_playlists')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		if ((string)$row['user_id'] === $userId) {
			return ['row' => $row, 'permission' => PlaylistShareService::PERMISSION_EDIT, 'shared' => false];
		}
		if ($requireOwner) {
			throw new NotFoundException();
		}
		$shares = $this->shareService();
		$permission = $shares !== null ? $shares->effectivePermission($userId, $playlistId) : 0;
		if ($permission < $minPermission) {
			throw new NotFoundException();
		}
		return ['row' => $row, 'permission' => $permission, 'shared' => true];
	}

	/**
	 * The share service is an OPTIONAL ctor dependency: the pre-IN-05
	 * Application.php factory did not pass it, and while that wiring is
	 * pending this accessor bridges the gap by lazily asking the server
	 * container (PlaylistShareService is fully autowireable). Once the
	 * factory passes the service explicitly this lazy path never runs.
	 * Any resolution failure degrades to owner-only playlists — never to
	 * an accidental grant.
	 */
	private function shareService(): ?PlaylistShareService
	{
		if ($this->shares === null && class_exists(\OC::class) && \OC::$server !== null) {
			try {
				$resolved = \OC::$server->get(PlaylistShareService::class);
				if ($resolved instanceof PlaylistShareService) {
					$this->shares = $resolved;
				}
			} catch (\Throwable) {
				// Sharing not resolvable in this context → owner-only mode.
			}
		}
		return $this->shares;
	}

	/** @param array<string, mixed> $row */
	private function formatPlaylistSummary(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'kind' => (string)$row['kind'],
			'isPinned' => (int)$row['is_pinned'] === 1,
			'sortMode' => isset($row['ui_sort']) ? (string)$row['ui_sort'] : 'manual',
			'defaultSpeed' => (int)$row['default_speed'],
			'coverFileId' => $row['cover_file_id'] !== null ? (int)$row['cover_file_id'] : null,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
			// Sharing fields (IN-05): owner uid + effective permission for the
			// requester; listPlaylists/getPlaylist override for shared rows.
			'owner' => (string)$row['user_id'],
			'permission' => PlaylistShareService::PERMISSION_EDIT,
			'shared' => false,
		];
	}
}
