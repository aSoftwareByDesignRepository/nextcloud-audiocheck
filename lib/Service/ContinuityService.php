<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Service;

use OCA\AudioCheck\Exception\AccessDeniedException;
use OCA\AudioCheck\Exception\ConflictException;
use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Exception\ValidationException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Continuity sync (SPEC IN-01 / BE-08): metadata-only sync of a user's
 * local-library progress, playlists and bookmark rows across devices.
 *
 * What this service stores is exactly the wire allowlist: fingerprints,
 * numeric positions/timestamps, booleans, sort-mode enums, playlist names
 * and bookmark notes. No titles, file names, paths, URIs or server file ids
 * ever enter these rows (IN-01-AC-5 / TH-07 / NN-14), and none of the free
 * text or fingerprints are logged (TH-12).
 *
 * Consistency model: eventual consistency with last-writer-wins on
 * `client_updated_at`; tombstones are high-water marks; a client stamp more
 * than {@see ContinuityMerge::SKEW_MS} ahead loses to the server copy. The
 * merge itself is pure ({@see ContinuityMerge}) — this class owns IO,
 * transactions, per-user serialization, caps and erasure.
 *
 * Bookmarks share `ac_bookmarks` with the server-track bookmark feature
 * (BE-15): continuity only ever touches rows where `file_id IS NULL AND
 * fingerprint IS NOT NULL` — a disjoint, identity-clean row set (A-05).
 * `client_uuid` is NOT NULL there, so continuity rows carry a deterministic
 * synthetic uuid derived from the (fingerprint, positionMs) merge key.
 */
class ContinuityService
{
	/** Per-request body cap (SPEC IN-01 caps). */
	public const MAX_REQUEST_BYTES = 1_048_576; // 1 MiB
	/** Per-request batch caps. */
	public const MAX_PROGRESS_BATCH = 500;
	public const MAX_PLAYLIST_BATCH = 100;
	public const MAX_BOOKMARK_BATCH = 500;
	/** Per-user storage caps — reject atomically, never truncate silently. */
	public const MAX_PROGRESS_ROWS = 20_000;
	public const MAX_BOOKMARK_ROWS = 10_000;
	public const MAX_PLAYLIST_ROWS = 200;
	public const MAX_PLAYLIST_ITEMS = 10_000;
	public const MAX_METADATA_BYTES = 2_097_152; // 2 MiB
	/** Tombstones are purged 90 days after their stamp (SPEC IN-01 retention). */
	public const TOMBSTONE_TTL_MS = 90 * 24 * 3600 * 1000;

	private const LOCK_PREFIX = 'ac-cont-';

	public function __construct(
		private IDBConnection $db,
		private UserPrefsService $prefs,
		private ITimeFactory $timeFactory,
		private ILockingProvider $locking,
	) {
	}

	// ── Read ────────────────────────────────────────────────────────────

	/**
	 * Whether this user opted in to continuity sync. The accessor ships with
	 * the personal-settings slice (UserPrefsService::wantsContinuity, pref key
	 * `continuityEnabled`); until it exists the opt-in is OFF — fail closed.
	 */
	public function isEnabled(string $userId): bool
	{
		return method_exists($this->prefs, 'wantsContinuity')
			&& $this->prefs->wantsContinuity($userId);
	}

	/**
	 * Full pull: every stored row incl. tombstones, wire-shaped.
	 *
	 * @return array{enabled:bool,serverTime:int,progress:list<array<string,mixed>>,playlists:list<array<string,mixed>>,bookmarks:list<array<string,mixed>>}
	 */
	public function getSnapshot(string $userId): array
	{
		return [
			'enabled' => $this->isEnabled($userId),
			'serverTime' => $this->nowMs(),
			'progress' => array_values(array_map(
				[$this, 'progressRowOut'],
				$this->loadProgressRows($userId, null),
			)),
			'playlists' => array_values(array_map(
				[$this, 'playlistRowOut'],
				$this->loadPlaylistRows($userId),
			)),
			'bookmarks' => array_values(array_map(
				[$this, 'bookmarkRowOut'],
				$this->loadBookmarkRows($userId),
			)),
		];
	}

	// ── Sync writes ─────────────────────────────────────────────────────

	/**
	 * Upsert a progress batch (LWW per fingerprint). Returns the winning row
	 * per input row — the whole batch is atomic (IN-01-AC-8).
	 *
	 * @param array<string, mixed> $body `{"progress": [...]}`
	 * @return list<array<string, mixed>>
	 */
	public function syncProgress(string $userId, array $body): array
	{
		$this->requireEnabled($userId);
		$error = '';
		$rows = ContinuityMerge::extractRows($body, 'progress', self::MAX_PROGRESS_BATCH, $error);
		if ($error !== '') {
			throw new ValidationException('Continuity payload is invalid.', 0, null, ['progress' => $error]);
		}
		$errors = [];
		$clean = ContinuityMerge::validateProgressRows($rows, $errors);
		if ($errors !== []) {
			throw new ValidationException('Continuity payload is invalid.', 0, null, $errors);
		}

		$nowMs = $this->nowMs();
		return $this->locked($userId, function () use ($userId, $clean, $nowMs): array {
			$this->db->beginTransaction();
			try {
				$fps = array_values(array_unique(array_column($clean, 'fingerprint')));
				$existing = $this->loadProgressRows($userId, $fps);
				$plan = ContinuityMerge::planProgress($existing, $clean, $nowMs);

				$existingCount = $this->countProgressRows($userId);
				$inserts = 0;
				foreach ($plan as $entry) {
					if ($entry['write'] && !isset($existing[$entry['key']])) {
						$inserts++;
					}
				}
				if ($existingCount + $inserts > self::MAX_PROGRESS_ROWS) {
					throw new ValidationException('Continuity progress limit reached.', 0, null, ['progress' => 'cap_exceeded']);
				}
				$this->assertMetadataBudget(
					$userId,
					($existingCount + $inserts) * ContinuityMerge::BYTES_PROGRESS_ROW,
					$this->playlistByteStats($userId),
					$this->bookmarkByteStats($userId),
				);

				foreach ($plan as $i => $entry) {
					if (!$entry['write']) {
						continue;
					}
					// Winners written now carry this request's server stamp.
					$plan[$i]['row']['serverUpdatedAt'] = $nowMs;
					$this->writeProgressRow($userId, $plan[$i]['row'], $nowMs);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}

			return array_map(fn (array $entry): array => $this->progressRowOut($entry['row'], $entry['conflict']), $plan);
		});
	}

	/**
	 * Upsert a playlist batch: creates, full-entity updates, item replacement
	 * and tombstones, LWW-merged per `clientUuid`. Returns the winning rows.
	 *
	 * @param array<string, mixed> $body `{"playlists": [...]}`
	 * @return list<array<string, mixed>>
	 */
	public function syncPlaylists(string $userId, array $body): array
	{
		$this->requireEnabled($userId);
		$error = '';
		$rows = ContinuityMerge::extractRows($body, 'playlists', self::MAX_PLAYLIST_BATCH, $error);
		if ($error !== '') {
			throw new ValidationException('Continuity payload is invalid.', 0, null, ['playlists' => $error]);
		}
		$errors = [];
		$clean = ContinuityMerge::validatePlaylistRows($rows, $errors);
		if ($errors !== []) {
			throw new ValidationException('Continuity payload is invalid.', 0, null, $errors);
		}

		$nowMs = $this->nowMs();
		return $this->locked($userId, function () use ($userId, $clean, $nowMs): array {
			$this->db->beginTransaction();
			try {
				$existing = $this->loadPlaylistRows($userId);
				$plan = ContinuityMerge::planPlaylists($existing, $clean, $nowMs);
				$final = $existing;
				foreach ($plan as $entry) {
					if ($entry['write']) {
						$final[$entry['key']] = $entry['row'];
					}
				}

				$live = 0;
				$items = 0;
				$playlistBytes = 0;
				foreach ($final as $row) {
					$playlistBytes += ContinuityMerge::BYTES_PLAYLIST_BASE + strlen((string)$row['name']);
					if (($row['deletedAt'] ?? null) === null) {
						$live++;
						$items += count($row['itemFingerprints']);
						$playlistBytes += count($row['itemFingerprints']) * ContinuityMerge::BYTES_PLAYLIST_ITEM;
					}
				}
				if ($live > self::MAX_PLAYLIST_ROWS) {
					throw new ValidationException('Continuity playlist limit reached.', 0, null, ['playlists' => 'cap_exceeded']);
				}
				if ($items > self::MAX_PLAYLIST_ITEMS) {
					throw new ValidationException('Continuity playlist item limit reached.', 0, null, ['playlists' => 'cap_exceeded']);
				}
				$this->assertMetadataBudget(
					$userId,
					$this->countProgressRows($userId) * ContinuityMerge::BYTES_PROGRESS_ROW,
					$playlistBytes,
					$this->bookmarkByteStats($userId),
				);

				foreach ($plan as $i => $entry) {
					if (!$entry['write']) {
						continue;
					}
					$plan[$i]['row']['serverUpdatedAt'] = $nowMs;
					$this->writePlaylistRow($userId, $plan[$i]['row'], $nowMs);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}

			return array_map(fn (array $entry): array => $this->playlistRowOut($entry['row'], $entry['conflict']), $plan);
		});
	}

	/**
	 * Upsert a bookmark batch (LWW per fingerprint+positionMs, tombstones).
	 * Only the fingerprint-keyed local rows are touched — server-track
	 * bookmark rows (`file_id`) belong to the bookmark feature, not here.
	 *
	 * @param array<string, mixed> $body `{"bookmarks": [...]}`
	 * @return list<array<string, mixed>>
	 */
	public function syncBookmarks(string $userId, array $body): array
	{
		$this->requireEnabled($userId);
		$error = '';
		$rows = ContinuityMerge::extractRows($body, 'bookmarks', self::MAX_BOOKMARK_BATCH, $error);
		if ($error !== '') {
			throw new ValidationException('Continuity payload is invalid.', 0, null, ['bookmarks' => $error]);
		}
		$errors = [];
		$clean = ContinuityMerge::validateBookmarkRows($rows, $errors);
		if ($errors !== []) {
			throw new ValidationException('Continuity payload is invalid.', 0, null, $errors);
		}

		$nowMs = $this->nowMs();
		return $this->locked($userId, function () use ($userId, $clean, $nowMs): array {
			$this->db->beginTransaction();
			try {
				$existing = $this->loadBookmarkRows($userId);
				$plan = ContinuityMerge::planBookmarks($existing, $clean, $nowMs);
				$final = $existing;
				foreach ($plan as $entry) {
					if ($entry['write']) {
						$final[$entry['key']] = $entry['row'];
					}
				}

				$live = 0;
				$bookmarkBytes = 0;
				foreach ($final as $row) {
					$bookmarkBytes += ContinuityMerge::BYTES_BOOKMARK_BASE + strlen((string)$row['note']);
					if (($row['deletedAt'] ?? null) === null) {
						$live++;
					}
				}
				if ($live > self::MAX_BOOKMARK_ROWS) {
					throw new ValidationException('Continuity bookmark limit reached.', 0, null, ['bookmarks' => 'cap_exceeded']);
				}
				$this->assertMetadataBudget(
					$userId,
					$this->countProgressRows($userId) * ContinuityMerge::BYTES_PROGRESS_ROW,
					$this->playlistByteStats($userId),
					$bookmarkBytes,
				);

				foreach ($plan as $entry) {
					if (!$entry['write']) {
						continue;
					}
					$this->writeBookmarkRow($userId, $entry['row']);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}

			return array_map(fn (array $entry): array => $this->bookmarkRowOut($entry['row'], $entry['conflict']), $plan);
		});
	}

	/**
	 * Server-side tombstone for one playlist (DELETE …/playlists/{clientUuid}).
	 * Unknown or malformed uuids collapse into the same NotFound signal —
	 * the route is an entity route, so it must not be an existence oracle.
	 * A tombstone for a not-yet-known uuid is still stored so the delete can
	 * propagate to devices that carry the playlist.
	 */
	public function deletePlaylist(string $userId, string $clientUuid): void
	{
		$this->requireEnabled($userId);
		if (!preg_match(ContinuityMerge::CLIENT_UUID_PATTERN, $clientUuid)) {
			throw new NotFoundException();
		}
		$nowMs = $this->nowMs();
		$this->locked($userId, function () use ($userId, $clientUuid, $nowMs): array {
			$this->db->beginTransaction();
			try {
				$existing = $this->loadPlaylistRows($userId);
				$row = $existing[$clientUuid] ?? null;
				// Tombstone stamp dominates the row's own stamps so an
				// equal-stamp client edit cannot resurrect it (tie → server
				// wins); only a genuinely newer update can.
				$stamp = $row === null
					? $nowMs
					: max($nowMs, (int)$row['updatedAt'], (int)($row['deletedAt'] ?? 0));
				if ($row !== null && $row['deletedAt'] !== null && (int)$row['deletedAt'] >= $stamp) {
					$this->db->commit();
					return [];
				}
				$winner = [
					'clientUuid' => $clientUuid,
					'name' => $row['name'] ?? '',
					'sortMode' => $row['sortMode'] ?? 'manual',
					'itemFingerprints' => [],
					'createdAt' => $row['createdAt'] ?? $stamp,
					'updatedAt' => $stamp,
					'deletedAt' => $stamp,
					'id' => $row['id'] ?? null,
				];
				$this->writePlaylistRow($userId, $winner, $stamp);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			return [];
		});
	}

	// ── Erasure ─────────────────────────────────────────────────────────

	/**
	 * Opt-out "Delete synced data" (IN-01-AC-6) and GDPR user erasure entry
	 * point: removes every continuity row for the user — progress, playlists
	 * incl. items, and fingerprint bookmark rows. Not gated on the opt-in
	 * flag: erasure must also work after the flag is already off.
	 */
	public function deleteAll(string $userId): void
	{
		$this->locked($userId, function () use ($userId): array {
			$this->db->beginTransaction();
			try {
				$this->deletePlaylistItemsForUser($userId);
				$this->deleteWhereUser('ac_continuity_playlists', $userId);
				$this->deleteWhereUser('ac_continuity_progress', $userId);
				$this->deleteContinuityBookmarks($userId);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			return [];
		});
	}

	/**
	 * Erasure hook for `UserDeletedListener` (GDPR): identical to deleteAll —
	 * the listener is owned by another crew and calls this method.
	 */
	public function purgeUser(string $userId): void
	{
		$this->deleteAll($userId);
	}

	/**
	 * Retention (SPEC IN-01): purge tombstones older than 90 days — playlist
	 * rows + their items, and fingerprint bookmark tombstones. Also reclaims
	 * orphaned item rows defensively.
	 *
	 * @return array{playlists:int,bookmarks:int,orphanedItems:int}
	 */
	public function purgeExpiredTombstones(): array
	{
		$cutoff = $this->nowMs() - self::TOMBSTONE_TTL_MS;
		$result = ['playlists' => 0, 'bookmarks' => 0, 'orphanedItems' => 0];

		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('ac_continuity_playlists')
			->where($qb->expr()->isNotNull('deleted_at'))
			->andWhere($qb->expr()->lt('deleted_at', $qb->createNamedParameter($cutoff, \PDO::PARAM_INT)));
		$stmt = $qb->executeQuery();
		$ids = [];
		while ($row = $stmt->fetch()) {
			$ids[] = (int)$row['id'];
		}
		$stmt->closeCursor();

		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('ac_continuity_playlist_items')
				->where($qb->expr()->in('playlist_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
			$qb = $this->db->getQueryBuilder();
			$qb->delete('ac_continuity_playlists')
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result['playlists'] += $qb->executeStatement();
		}

		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_bookmarks')
			->where($qb->expr()->isNull('file_id'))
			->andWhere($qb->expr()->isNotNull('fingerprint'))
			->andWhere($qb->expr()->isNotNull('deleted_at'))
			->andWhere($qb->expr()->lt('deleted_at', $qb->createNamedParameter($cutoff, \PDO::PARAM_INT)));
		$result['bookmarks'] = $qb->executeStatement();

		// Orphan sweep: item rows whose playlist is gone entirely.
		$sub = $this->db->getQueryBuilder();
		$sub->select('id')->from('ac_continuity_playlists');
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_continuity_playlist_items')
			->where('playlist_id NOT IN (' . $sub->getSQL() . ')');
		$result['orphanedItems'] = $qb->executeStatement();

		return $result;
	}

	// ── Row IO ──────────────────────────────────────────────────────────

	/**
	 * @param list<string>|null $fps restrict to these fingerprints (null = all)
	 * @return array<string, array<string, mixed>> keyed by fingerprint
	 */
	private function loadProgressRows(string $userId, ?array $fps): array
	{
		$out = [];
		foreach ($fps === null ? [null] : array_chunk($fps, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from('ac_continuity_progress')
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
			if ($chunk !== null) {
				if ($chunk === []) {
					return [];
				}
				$qb->andWhere($qb->expr()->in('fingerprint', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			}
			$stmt = $qb->executeQuery();
			while ($row = $stmt->fetch()) {
				$out[$row['fingerprint']] = $this->progressRowIn($row);
			}
			$stmt->closeCursor();
		}
		return $out;
	}

	/** @return array<string, array<string, mixed>> keyed by client_uuid */
	private function loadPlaylistRows(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('ac_continuity_playlists')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$stmt = $qb->executeQuery();
		$out = [];
		$ids = [];
		while ($row = $stmt->fetch()) {
			$out[$row['client_uuid']] = $this->playlistRowIn($row);
			$ids[] = (int)$row['id'];
		}
		$stmt->closeCursor();
		foreach ($this->loadItemFingerprints($ids) as $playlistId => $fps) {
			foreach ($out as &$pl) {
				if ((int)$pl['id'] === $playlistId) {
					$pl['itemFingerprints'] = $fps;
				}
			}
			unset($pl);
		}
		foreach ($out as &$pl) {
			// A tombstone never carries items back — normalize stale leftovers.
			if ($pl['deletedAt'] !== null) {
				$pl['itemFingerprints'] = [];
			}
		}
		unset($pl);
		return $out;
	}

	/** @return array<string, array<string, mixed>> keyed by fingerprint:positionMs */
	private function loadBookmarkRows(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('file_id'))
			->andWhere($qb->expr()->isNotNull('fingerprint'));
		$stmt = $qb->executeQuery();
		$out = [];
		while ($row = $stmt->fetch()) {
			$out[ContinuityMerge::bookmarkKey($row['fingerprint'], (int)$row['position_ms'])] = $this->bookmarkRowIn($row);
		}
		$stmt->closeCursor();
		return $out;
	}

	/**
	 * @param list<int> $playlistIds
	 * @return array<int, list<string>>
	 */
	private function loadItemFingerprints(array $playlistIds): array
	{
		$out = [];
		foreach (array_chunk($playlistIds, 500) as $chunk) {
			if ($chunk === []) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('playlist_id', 'fingerprint')
				->from('ac_continuity_playlist_items')
				->where($qb->expr()->in('playlist_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('sort_order', 'ASC')
				->addOrderBy('id', 'ASC');
			$stmt = $qb->executeQuery();
			while ($row = $stmt->fetch()) {
				$out[(int)$row['playlist_id']][] = (string)$row['fingerprint'];
			}
			$stmt->closeCursor();
		}
		return $out;
	}

	private function writeProgressRow(string $userId, array $row, int $nowMs): void
	{
		if (!empty($row['id'])) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('ac_continuity_progress')
				->set('position_ms', $qb->createNamedParameter($row['positionMs'], \PDO::PARAM_INT))
				->set('duration_ms', $qb->createNamedParameter($row['durationMs'], \PDO::PARAM_INT))
				->set('playback_speed', $qb->createNamedParameter($row['playbackSpeed'], \PDO::PARAM_INT))
				->set('finished', $qb->createNamedParameter($row['finished'] ? 1 : 0, \PDO::PARAM_INT))
				->set('client_updated_at', $qb->createNamedParameter($row['updatedAt'], \PDO::PARAM_INT))
				->set('server_updated_at', $qb->createNamedParameter($nowMs, \PDO::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], \PDO::PARAM_INT)));
			$qb->executeStatement();
			return;
		}
		// unique-conflict:ok the per-user lock serializes writers; a loser of a
		// race predating the lock sees the winner's row on the next cycle.
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ac_continuity_progress')->values([
			'user_id' => $qb->createNamedParameter($userId),
			'fingerprint' => $qb->createNamedParameter($row['fingerprint']),
			'position_ms' => $qb->createNamedParameter($row['positionMs'], \PDO::PARAM_INT),
			'duration_ms' => $qb->createNamedParameter($row['durationMs'], \PDO::PARAM_INT),
			'playback_speed' => $qb->createNamedParameter($row['playbackSpeed'], \PDO::PARAM_INT),
			'finished' => $qb->createNamedParameter($row['finished'] ? 1 : 0, \PDO::PARAM_INT),
			'client_updated_at' => $qb->createNamedParameter($row['updatedAt'], \PDO::PARAM_INT),
			'server_updated_at' => $qb->createNamedParameter($nowMs, \PDO::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	private function writePlaylistRow(string $userId, array $row, int $nowMs): void
	{
		$playlistId = isset($row['id']) && $row['id'] !== null ? (int)$row['id'] : null;
		if ($playlistId === null) {
			try {
				$playlistId = $this->insertPlaylist($userId, $row, $nowMs);
			} catch (DBException $e) {
				if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				$found = $this->findPlaylistByUuid($userId, $row['clientUuid']);
				if ($found === null) {
					throw $e;
				}
				$playlistId = (int)$found['id'];
				$this->updatePlaylist($playlistId, $row, $nowMs);
			}
		} else {
			$this->updatePlaylist($playlistId, $row, $nowMs);
		}
		$this->replacePlaylistItems($playlistId, $row['itemFingerprints']);
	}

	private function insertPlaylist(string $userId, array $row, int $nowMs): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ac_continuity_playlists')->values([
			'user_id' => $qb->createNamedParameter($userId),
			'client_uuid' => $qb->createNamedParameter($row['clientUuid']),
			'name' => $qb->createNamedParameter($row['name']),
			'sort_mode' => $qb->createNamedParameter($row['sortMode']),
			'client_created_at' => $qb->createNamedParameter($row['createdAt'], \PDO::PARAM_INT),
			'client_updated_at' => $qb->createNamedParameter($row['updatedAt'], \PDO::PARAM_INT),
			'server_updated_at' => $qb->createNamedParameter($nowMs, \PDO::PARAM_INT),
			'deleted_at' => $row['deletedAt'] === null
				? $qb->createNamedParameter(null, \PDO::PARAM_NULL)
				: $qb->createNamedParameter($row['deletedAt'], \PDO::PARAM_INT),
		]);
		$qb->executeStatement();
		return (int)$qb->getLastInsertId();
	}

	private function updatePlaylist(int $playlistId, array $row, int $nowMs): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update('ac_continuity_playlists')
			->set('name', $qb->createNamedParameter($row['name']))
			->set('sort_mode', $qb->createNamedParameter($row['sortMode']))
			->set('client_created_at', $qb->createNamedParameter($row['createdAt'], \PDO::PARAM_INT))
			->set('client_updated_at', $qb->createNamedParameter($row['updatedAt'], \PDO::PARAM_INT))
			->set('server_updated_at', $qb->createNamedParameter($nowMs, \PDO::PARAM_INT))
			->set('deleted_at', $row['deletedAt'] === null
				? $qb->createNamedParameter(null, \PDO::PARAM_NULL)
				: $qb->createNamedParameter($row['deletedAt'], \PDO::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	/** @param list<string> $fps */
	private function replacePlaylistItems(int $playlistId, array $fps): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_continuity_playlist_items')
			->where($qb->expr()->eq('playlist_id', $qb->createNamedParameter($playlistId, \PDO::PARAM_INT)));
		$qb->executeStatement();
		$sort = 0;
		foreach ($fps as $fp) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ac_continuity_playlist_items')->values([
				'playlist_id' => $qb->createNamedParameter($playlistId, \PDO::PARAM_INT),
				'fingerprint' => $qb->createNamedParameter($fp),
				'sort_order' => $qb->createNamedParameter($sort, \PDO::PARAM_INT),
			]);
			$qb->executeStatement();
			$sort++;
		}
	}

	private function writeBookmarkRow(string $userId, array $row): void
	{
		if (!empty($row['id'])) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('ac_bookmarks')
				->set('note', $qb->createNamedParameter($row['note']))
				->set('created_at', $qb->createNamedParameter($row['createdAt'], \PDO::PARAM_INT))
				->set('updated_at', $qb->createNamedParameter($row['updatedAt'], \PDO::PARAM_INT))
				->set('deleted_at', $row['deletedAt'] === null
					? $qb->createNamedParameter(null, \PDO::PARAM_NULL)
					: $qb->createNamedParameter($row['deletedAt'], \PDO::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], \PDO::PARAM_INT)))
				// Defense in depth: never touch a server-track bookmark row.
				->andWhere($qb->expr()->isNull('file_id'));
			$qb->executeStatement();
			return;
		}
		try {
			$this->insertBookmark($userId, $row);
		} catch (DBException $e) {
			if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			$found = $this->findBookmark($userId, $row['fingerprint'], $row['positionMs']);
			if ($found === null) {
				throw $e;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('ac_bookmarks')
				->set('note', $qb->createNamedParameter($row['note']))
				->set('created_at', $qb->createNamedParameter($row['createdAt'], \PDO::PARAM_INT))
				->set('updated_at', $qb->createNamedParameter($row['updatedAt'], \PDO::PARAM_INT))
				->set('deleted_at', $row['deletedAt'] === null
					? $qb->createNamedParameter(null, \PDO::PARAM_NULL)
					: $qb->createNamedParameter($row['deletedAt'], \PDO::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$found['id'], \PDO::PARAM_INT)))
				->andWhere($qb->expr()->isNull('file_id'));
			$qb->executeStatement();
		}
	}

	private function insertBookmark(string $userId, array $row): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ac_bookmarks')->values([
			'user_id' => $qb->createNamedParameter($userId),
			// Deterministic synthetic uuid: the (user,fingerprint,position) merge
			// key — 64 chars, digest-derived, no user content.
			'client_uuid' => $qb->createNamedParameter('cb' . substr(hash('sha256', $row['fingerprint'] . ':' . $row['positionMs']), 0, 62)),
			'file_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
			'fingerprint' => $qb->createNamedParameter($row['fingerprint']),
			'position_ms' => $qb->createNamedParameter($row['positionMs'], \PDO::PARAM_INT),
			'note' => $qb->createNamedParameter($row['note']),
			'created_at' => $qb->createNamedParameter($row['createdAt'], \PDO::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($row['updatedAt'], \PDO::PARAM_INT),
			'deleted_at' => $row['deletedAt'] === null
				? $qb->createNamedParameter(null, \PDO::PARAM_NULL)
				: $qb->createNamedParameter($row['deletedAt'], \PDO::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	// ── Cap aggregates ──────────────────────────────────────────────────

	private function countProgressRows(string $userId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('*'), 'cnt')
			->from('ac_continuity_progress')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function playlistByteStats(string $userId): int
	{
		// LENGTH() exists on MySQL, PostgreSQL and SQLite; byte-vs-char
		// semantics differ slightly, which a coarse budget tolerates.
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($qb->createFunction('COALESCE(SUM(LENGTH(name)), 0)'), 'names')
			->from('ac_continuity_playlists')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$row = $qb->executeQuery()->fetch();
		$playlists = (int)($row['cnt'] ?? 0);
		$names = (int)($row['names'] ?? 0);

		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('i.id'))
			->from('ac_continuity_playlist_items', 'i')
			->innerJoin('i', 'ac_continuity_playlists', 'p', 'i.playlist_id = p.id')
			->where($qb->expr()->eq('p.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('p.deleted_at'));
		$items = (int)$qb->executeQuery()->fetchOne();

		return $playlists * ContinuityMerge::BYTES_PLAYLIST_BASE + $names + $items * ContinuityMerge::BYTES_PLAYLIST_ITEM;
	}

	private function bookmarkByteStats(string $userId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($qb->createFunction('COALESCE(SUM(LENGTH(note)), 0)'), 'notes')
			->from('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('file_id'))
			->andWhere($qb->expr()->isNotNull('fingerprint'));
		$row = $qb->executeQuery()->fetch();
		return (int)($row['cnt'] ?? 0) * ContinuityMerge::BYTES_BOOKMARK_BASE + (int)($row['notes'] ?? 0);
	}

	private function assertMetadataBudget(string $userId, int $progressBytes, int $playlistBytes, int $bookmarkBytes): void
	{
		if ($progressBytes + $playlistBytes + $bookmarkBytes > self::MAX_METADATA_BYTES) {
			throw new ValidationException('Continuity metadata limit reached.', 0, null, ['continuity' => 'cap_exceeded']);
		}
	}

	// ── Purge helpers ───────────────────────────────────────────────────

	private function deletePlaylistItemsForUser(string $userId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('ac_continuity_playlists')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$stmt = $qb->executeQuery();
		$ids = [];
		while ($row = $stmt->fetch()) {
			$ids[] = (int)$row['id'];
		}
		$stmt->closeCursor();
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('ac_continuity_playlist_items')
				->where($qb->expr()->in('playlist_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}

	private function deleteWhereUser(string $table, string $userId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	private function deleteContinuityBookmarks(string $userId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('file_id'))
			->andWhere($qb->expr()->isNotNull('fingerprint'));
		$qb->executeStatement();
	}

	// ── Row shape converters ────────────────────────────────────────────

	/** @return array<string, mixed> normalized stored row */
	private function progressRowIn(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'fingerprint' => (string)$row['fingerprint'],
			'positionMs' => (int)$row['position_ms'],
			'durationMs' => (int)$row['duration_ms'],
			'playbackSpeed' => (int)$row['playback_speed'],
			'finished' => (int)$row['finished'] === 1,
			'updatedAt' => (int)$row['client_updated_at'],
			'deletedAt' => null,
			'serverUpdatedAt' => (int)$row['server_updated_at'],
		];
	}

	/** @return array<string, mixed> normalized stored row */
	private function playlistRowIn(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'clientUuid' => (string)$row['client_uuid'],
			'name' => (string)$row['name'],
			'sortMode' => (string)$row['sort_mode'],
			'itemFingerprints' => [],
			'createdAt' => (int)$row['client_created_at'],
			'updatedAt' => (int)$row['client_updated_at'],
			'deletedAt' => $row['deleted_at'] === null ? null : (int)$row['deleted_at'],
			'serverUpdatedAt' => (int)$row['server_updated_at'],
		];
	}

	/** @return array<string, mixed> normalized stored row */
	private function bookmarkRowIn(array $row): array
	{
		// `ac_bookmarks` is shared with the server-track bookmark feature
		// (BE-15), which stamps created_at/updated_at in SECONDS. Continuity
		// rows are client-millisecond stamped — normalize legacy second-scale
		// values so both kinds compare correctly under LWW (a seconds stamp is
		// always < 1e11; a real ms stamp today is ~1.7e12).
		return [
			'id' => (int)$row['id'],
			'fingerprint' => (string)$row['fingerprint'],
			'positionMs' => (int)$row['position_ms'],
			'note' => (string)($row['note'] ?? ''),
			'createdAt' => self::msOrSeconds((int)$row['created_at']),
			'updatedAt' => self::msOrSeconds((int)$row['updated_at']),
			'deletedAt' => $row['deleted_at'] === null ? null : self::msOrSeconds((int)$row['deleted_at']),
		];
	}

	private static function msOrSeconds(int $value): int
	{
		return $value > 0 && $value < 100_000_000_000 ? $value * 1000 : $value;
	}

	// ── Wire serializers (allowlist only — never user_id, never ids) ────

	/** @return array<string, mixed> */
	private function progressRowOut(array $row, bool $conflict = false): array
	{
		$out = [
			'fingerprint' => $row['fingerprint'],
			'positionMs' => (int)$row['positionMs'],
			'durationMs' => (int)$row['durationMs'],
			'playbackSpeed' => (int)$row['playbackSpeed'],
			'finished' => (bool)$row['finished'],
			'updatedAt' => (int)$row['updatedAt'],
			'serverUpdatedAt' => (int)$row['serverUpdatedAt'],
		];
		if ($conflict) {
			$out['conflict'] = true;
		}
		return $out;
	}

	/** @return array<string, mixed> */
	private function playlistRowOut(array $row, bool $conflict = false): array
	{
		$out = [
			'clientUuid' => $row['clientUuid'],
			'name' => $row['name'],
			'sortMode' => $row['sortMode'],
			'itemFingerprints' => array_values($row['itemFingerprints']),
			'createdAt' => (int)$row['createdAt'],
			'updatedAt' => (int)$row['updatedAt'],
			'deletedAt' => $row['deletedAt'] === null ? null : (int)$row['deletedAt'],
			'serverUpdatedAt' => (int)$row['serverUpdatedAt'],
		];
		if ($conflict) {
			$out['conflict'] = true;
		}
		return $out;
	}

	/** @return array<string, mixed> */
	private function bookmarkRowOut(array $row, bool $conflict = false): array
	{
		$out = [
			'fingerprint' => $row['fingerprint'],
			'positionMs' => (int)$row['positionMs'],
			'note' => (string)$row['note'],
			'createdAt' => (int)$row['createdAt'],
			'updatedAt' => (int)$row['updatedAt'],
			'deletedAt' => $row['deletedAt'] === null ? null : (int)$row['deletedAt'],
		];
		if ($conflict) {
			$out['conflict'] = true;
		}
		return $out;
	}

	// ── Plumbing ────────────────────────────────────────────────────────

	private function nowMs(): int
	{
		return $this->timeFactory->getTime() * 1000;
	}

	private function requireEnabled(string $userId): void
	{
		if (!$this->isEnabled($userId)) {
			throw new AccessDeniedException();
		}
	}

	private function findPlaylistByUuid(string $userId, string $uuid): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('ac_continuity_playlists')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('client_uuid', $qb->createNamedParameter($uuid)))
			->setMaxResults(1);
		$stmt = $qb->executeQuery();
		$row = $stmt->fetch();
		$stmt->closeCursor();
		return $row === false ? null : $this->playlistRowIn($row);
	}

	private function findBookmark(string $userId, string $fingerprint, int $positionMs): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('file_id'))
			->andWhere($qb->expr()->eq('fingerprint', $qb->createNamedParameter($fingerprint)))
			->andWhere($qb->expr()->eq('position_ms', $qb->createNamedParameter($positionMs, \PDO::PARAM_INT)))
			->setMaxResults(1);
		$stmt = $qb->executeQuery();
		$row = $stmt->fetch();
		$stmt->closeCursor();
		return $row === false ? null : $this->bookmarkRowIn($row);
	}

	/**
	 * Serialize all writes for one user behind a short-lived exclusive lock
	 * (two devices sync rarely, but a stale timestamp merge must be atomic).
	 *
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 */
	private function locked(string $userId, callable $fn)
	{
		$key = self::LOCK_PREFIX . md5($userId);
		$acquired = false;
		$deadline = microtime(true) + 0.6;
		do {
			try {
				$this->locking->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				$acquired = true;
			} catch (LockedException) {
				usleep(random_int(15_000, 40_000));
			}
		} while (!$acquired && microtime(true) < $deadline);
		if (!$acquired) {
			throw new ConflictException('Continuity sync is busy; retry.');
		}
		try {
			return $fn();
		} finally {
			$this->locking->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
