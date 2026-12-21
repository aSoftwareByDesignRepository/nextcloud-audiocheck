<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Service;

use OCA\AudioCheck\Exception\InternalErrorException;
use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Exception\ValidationException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * UX-03 / BE-15 — server-side bookmark store (`ac_bookmarks`).
 *
 * Contract (SPEC §24 UX-03 / §34.5 A-05):
 * - Exactly one identity per row: `file_id` (server tracks) OR `fingerprint`
 *   (local tracks synced by IN-01 continuity). Rows violating this are skipped
 *   on read with a debug log and are removed by {@see repairInvalidIdentities()}
 *   (never silently merged).
 * - `client_uuid` is the mobile outbox idempotency key: unique
 *   (user_id, client_uuid); a replayed create returns the existing row,
 *   including a tombstone (tombstone wins over a stale create replay).
 * - A create within ±1 s of an existing live bookmark on the same identity
 *   updates that bookmark instead of duplicating it.
 * - Position is clamped to [0, duration] on read and write (track duration
 *   from ac_tracks→ac_file_meta; unknown duration = no upper bound).
 * - DELETE is a tombstone (deleted_at) so continuity LWW can converge; a
 *   deleted-track cascade (purgeFile) and GDPR erasure (purgeUser) hard-delete.
 * - Lazy prune on read: file_id rows whose ac_tracks row vanished are skipped
 *   (the cascade is also wired eagerly via purgeFile()).
 * - Notes are user content: stored raw, never HTML-escaped server-side (TH-03 —
 *   output encoding is the renderer's job), never logged, capped at 1000 chars.
 *
 * All queries use bound parameters and ANSI-portable predicates only — no
 * backticks, no MySQL-isms (mysql+pgsql are both declared). See
 * PostgresPortabilityContractTest.
 */
class BookmarkService
{
	/** Matches the ac_bookmarks.note varchar(1000) column. */
	public const NOTE_MAX_LENGTH = 1000;

	/** SPEC UX-03 cap: beyond → localized 422 invalid_input. */
	public const MAX_PER_USER = 10000;

	/** SPEC UX-03: a create within ±1 s of an existing bookmark merges into it. */
	public const MERGE_WINDOW_MS = 1000;

	/** Row batch per repair run; the job re-runs daily until clean. */
	public const REPAIR_BATCH_SIZE = 500;

	/** Continuity fingerprints are SHA-256 digests (IN-01 allowlist shape). */
	private const FINGERPRINT_PATTERN = '/^[0-9a-f]{64}$/';

	public function __construct(
		private IDBConnection $db,
		private FileAccessService $fileAccess,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Live bookmarks for a user, ordered by position. Optional identity
	 * filters. Invalid-identity and track-less rows are skipped on read
	 * (lazy prune, SPEC §24 lifecycle / §34.5 A-05).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listBookmarks(string $userId, ?int $fileId = null, ?string $fingerprint = null): array
	{
		if ($userId === '') {
			return [];
		}
		if ($fileId !== null && $fileId < 1) {
			throw new ValidationException('Invalid bookmark filter.', 0, null, ['fileId' => 'Invalid file id.']);
		}
		if ($fingerprint !== null) {
			// A malformed filter shape matches nothing — not a valid query input.
			$fingerprint = self::normalizeFingerprint($fingerprint);
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('b.*')
			->selectAlias('t.id', 'bm_track_id')
			->selectAlias('m.duration_ms', 'bm_duration_ms')
			->from('ac_bookmarks', 'b')
			->leftJoin('b', 'ac_tracks', 't', $qb->expr()->andX(
				$qb->expr()->eq('t.user_id', 'b.user_id'),
				$qb->expr()->eq('t.file_id', 'b.file_id'),
			))
			->leftJoin('t', 'ac_file_meta', 'm', $qb->expr()->eq('t.meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('b.deleted_at'))
			->orderBy('b.position_ms', 'ASC')
			->addOrderBy('b.id', 'ASC');
		if ($fileId !== null) {
			$qb->andWhere($qb->expr()->eq('b.file_id', $qb->createNamedParameter($fileId, \PDO::PARAM_INT)));
		}
		if ($fingerprint !== null) {
			$qb->andWhere($qb->expr()->eq('b.fingerprint', $qb->createNamedParameter($fingerprint)));
		}

		$result = $qb->executeQuery();
		$items = [];
		while ($row = $result->fetch()) {
			$bookmark = $this->rowToBookmark($row, $userId);
			if ($bookmark !== null) {
				$items[] = $bookmark;
			}
		}
		$result->closeCursor();
		return $items;
	}

	/**
	 * Idempotent upsert. Exactly one of $fileId/$fingerprint must be set.
	 *
	 * Order: validation → clientUuid replay → ±1 s merge → cap → insert
	 * (unique-violation retry for concurrent same-uuid creates).
	 *
	 * @return array<string, mixed>
	 */
	public function createBookmark(
		string $userId,
		?int $fileId,
		?string $fingerprint,
		int $positionMs,
		?string $note,
		string $clientUuid,
	): array {
		if ($userId === '') {
			throw new NotFoundException();
		}
		if ($fileId !== null && $fileId < 1) {
			throw new ValidationException('A valid fileId or fingerprint is required.', 0, null, ['fileId' => 'Invalid file id.']);
		}
		if ($fingerprint !== null) {
			$fingerprint = self::normalizeFingerprint($fingerprint);
		}
		if (($fileId === null) === ($fingerprint === null)) {
			throw new ValidationException('A valid fileId or fingerprint is required.', 0, null, ['fileId' => 'Exactly one of fileId or fingerprint is required.']);
		}
		$clientUuid = trim($clientUuid);
		if ($clientUuid === '' || mb_strlen($clientUuid, 'UTF-8') > 64) {
			throw new ValidationException('A client UUID is required.', 0, null, ['clientUuid' => 'A client UUID is required.']);
		}
		$note = self::normalizeNote($note);

		$durationMs = null;
		if ($fileId !== null) {
			// "Visible audio track": readable audio file AND an indexed track
			// row. Both miss shapes collapse to the same not-found (no oracle).
			$this->fileAccess->resolveReadableFile($userId, $fileId);
			$durationMs = $this->trackDurationMs($userId, $fileId);
			if ($durationMs === null) {
				throw new NotFoundException();
			}
		}
		$positionMs = self::clampPositionMs($positionMs, $durationMs);

		// NN-25 / UX-03-AC-9: outbox replay — same clientUuid returns the
		// existing row (including a tombstone; tombstone wins).
		$existing = $this->findByClientUuid($userId, $clientUuid);
		if ($existing !== null) {
			return $this->formatRow($existing, null);
		}

		// UX-03: a create within ±1 s on the same identity updates the nearest
		// bookmark instead of duplicating it.
		$mergeRow = $this->findMergeCandidate($userId, $fileId, $fingerprint, $positionMs);
		if ($mergeRow !== null) {
			$now = $this->timeFactory->getTime();
			$qb = $this->db->getQueryBuilder();
			$qb->update('ac_bookmarks')
				->set('position_ms', $qb->createNamedParameter($positionMs, \PDO::PARAM_INT))
				->set('note', $qb->createNamedParameter($note, $note === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR))
				->set('updated_at', $qb->createNamedParameter($now, \PDO::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$mergeRow['id'], \PDO::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->isNull('deleted_at'));
			$qb->executeStatement();
			$merged = $this->findRowById($userId, (int)$mergeRow['id']);
			return $merged !== null ? $this->formatRow($merged, $durationMs) : $this->formatRow($mergeRow, $durationMs);
		}

		if ($this->countLive($userId) >= self::MAX_PER_USER) {
			throw new ValidationException('Too many bookmarks.');
		}

		$now = $this->timeFactory->getTime();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ac_bookmarks')
				->values([
					'user_id' => $qb->createNamedParameter($userId),
					'client_uuid' => $qb->createNamedParameter($clientUuid),
					'file_id' => $qb->createNamedParameter($fileId, $fileId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'fingerprint' => $qb->createNamedParameter($fingerprint, $fingerprint === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
					'position_ms' => $qb->createNamedParameter($positionMs, \PDO::PARAM_INT),
					'note' => $qb->createNamedParameter($note, $note === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
					'created_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
					'updated_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
				]);
			$qb->executeStatement();
		} catch (DBException $e) {
			// Concurrent create on the same (user_id, client_uuid) — the
			// unique index already guarantees single-row idempotency.
			if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}

		$row = $this->findByClientUuid($userId, $clientUuid);
		if ($row === null) {
			throw new InternalErrorException('Bookmark save failed after retry.');
		}
		return $this->formatRow($row, $durationMs);
	}

	/**
	 * Update position and/or note on a live, valid bookmark the user owns.
	 * Missing, foreign, tombstoned and orphaned (track gone) ids all collapse
	 * to the same NotFoundException (uniform 404 at the API boundary).
	 *
	 * @return array<string, mixed>
	 */
	public function updateBookmark(string $userId, int $id, ?int $positionMs, ?string $note): array
	{
		$row = $this->findValidRow($userId, $id);
		// Tri-state note: null = keep, '' = clear, text = set — normalizeNote
		// maps '' to NULL, so the "was provided" flag must be captured first.
		$noteProvided = $note !== null;
		if ($noteProvided) {
			$note = self::normalizeNote($note);
		}
		$durationMs = null;
		if ($row['file_id'] !== null) {
			$durationMs = $this->trackDurationMs($userId, (int)$row['file_id']);
		}

		if ($positionMs === null && !$noteProvided) {
			return $this->formatRow($row, $durationMs);
		}

		$now = $this->timeFactory->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('ac_bookmarks')
			->set('updated_at', $qb->createNamedParameter($now, \PDO::PARAM_INT));
		if ($positionMs !== null) {
			$qb->set('position_ms', $qb->createNamedParameter(self::clampPositionMs($positionMs, $durationMs), \PDO::PARAM_INT));
		}
		if ($noteProvided) {
			$qb->set('note', $qb->createNamedParameter($note, $note === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$qb->executeStatement();

		$fresh = $this->findRowById($userId, (int)$row['id']);
		return $this->formatRow($fresh ?? $row, $durationMs);
	}

	/**
	 * Tombstone a bookmark (deleted_at). Missing, foreign and already-deleted
	 * ids return the identical NotFoundException → uniform 404.
	 *
	 * @return array<string, mixed> The tombstoned row (deletedAt set).
	 */
	public function deleteBookmark(string $userId, int $id): array
	{
		$row = $this->findValidRow($userId, $id);
		$now = $this->timeFactory->getTime();

		$qb = $this->db->getQueryBuilder();
		$qb->update('ac_bookmarks')
			->set('deleted_at', $qb->createNamedParameter($now, \PDO::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter($now, \PDO::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$qb->executeStatement();

		$fresh = $this->findRowById($userId, (int)$row['id']);
		return $this->formatRow($fresh ?? $row, null);
	}

	/**
	 * Track-deletion cascade (UX-03 lifecycle / UX-03-AC-5): hard-delete the
	 * file_id rows of one track. Wired from the track-removal path; read-side
	 * lazy prune already hides them even without the eager call.
	 */
	public function purgeFile(string $userId, int $fileId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, \PDO::PARAM_INT)));
		return $qb->executeStatement();
	}

	/**
	 * GDPR erasure hook for UserDeletedListener (same contract as the other
	 * services' purgeUser / purgeUserData methods).
	 */
	public function purgeUser(string $userId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $qb->executeStatement();
	}

	/**
	 * A-05 repair path: hard-delete rows that violate the exactly-one-identity
	 * invariant (both or neither of file_id/fingerprint set). Reports the
	 * count; never merges invalid rows into anything. Note/fingerprint
	 * content is never logged (privacy contract).
	 *
	 * @return int number of deleted rows
	 */
	public function repairInvalidIdentities(int $limit = self::REPAIR_BATCH_SIZE): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'user_id')
			->from('ac_bookmarks')
			->where($qb->expr()->orX(
				$qb->expr()->andX(
					$qb->expr()->isNull('file_id'),
					$qb->expr()->isNull('fingerprint'),
				),
				$qb->expr()->andX(
					$qb->expr()->isNotNull('file_id'),
					$qb->expr()->isNotNull('fingerprint'),
				),
			))
			->setMaxResults(max(1, $limit));
		$result = $qb->executeQuery();
		$ids = [];
		$userIds = [];
		while ($row = $result->fetch()) {
			$ids[] = (int)$row['id'];
			$userIds[] = (string)$row['user_id'];
		}
		$result->closeCursor();

		foreach ($ids as $i => $id) {
			$this->logger->debug('AudioCheck: removing invalid-identity bookmark row', [
				'app' => 'audiocheck',
				'bookmarkId' => $id,
				'userId' => $userIds[$i],
			]);
		}
		foreach ($ids as $id) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('ac_bookmarks')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
			$qb->executeStatement();
		}
		return count($ids);
	}

	// ── Validation helpers (pure — unit-testable without a DB) ────────────

	/**
	 * Normalize a client fingerprint to canonical lowercase-hex form.
	 *
	 * @throws ValidationException with fields['fingerprint']
	 */
	public static function normalizeFingerprint(string $fingerprint): string
	{
		$fingerprint = strtolower(trim($fingerprint));
		if (!preg_match(self::FINGERPRINT_PATTERN, $fingerprint)) {
			throw new ValidationException('Invalid fingerprint.', 0, null, ['fingerprint' => 'Invalid fingerprint.']);
		}
		return $fingerprint;
	}

	/**
	 * Trim a note; empty → null. Rejects over-cap and non-UTF-8 content —
	 * never truncates silently (US-022 AC-5 / NN-24).
	 *
	 * @throws ValidationException with fields['note']
	 */
	public static function normalizeNote(?string $note): ?string
	{
		if ($note === null) {
			return null;
		}
		$note = trim($note);
		if ($note === '') {
			return null;
		}
		if (!mb_check_encoding($note, 'UTF-8')) {
			throw new ValidationException('Invalid bookmark note.', 0, null, ['note' => 'Invalid bookmark note.']);
		}
		if (mb_strlen($note, 'UTF-8') > self::NOTE_MAX_LENGTH) {
			throw new ValidationException('Bookmark note is too long.', 0, null, ['note' => 'A bookmark note may be at most 1000 characters.']);
		}
		return $note;
	}

	/**
	 * Clamp position into [0, duration]. Unknown/zero duration = no upper
	 * bound (SPEC UX-03 failure mode: "position beyond duration (clamp)").
	 */
	public static function clampPositionMs(int $positionMs, ?int $durationMs): int
	{
		$max = ($durationMs !== null && $durationMs > 0) ? $durationMs : PHP_INT_MAX;
		return max(0, min($positionMs, $max));
	}

	// ── Row access ────────────────────────────────────────────────────────

	/** @return array<string, mixed>|null */
	private function findByClientUuid(string $userId, string $clientUuid): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('client_uuid', $qb->createNamedParameter($clientUuid)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	/** @return array<string, mixed>|null */
	private function findRowById(string $userId, int $id): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	/**
	 * Live row that also passes the read-path validity rules (exactly one
	 * identity; file_id rows need a live track). Everything else →
	 * NotFoundException, identical to "doesn't exist" (uniform 404).
	 *
	 * @return array<string, mixed>
	 */
	private function findValidRow(string $userId, int $id): array
	{
		$row = $this->findRowById($userId, $id);
		if ($row === null || $row['deleted_at'] !== null) {
			throw new NotFoundException();
		}
		$hasFile = $row['file_id'] !== null;
		$hasFp = $row['fingerprint'] !== null;
		if ($hasFile === $hasFp) {
			// Invalid identity — invisible to clients (A-05).
			throw new NotFoundException();
		}
		if ($hasFile && $this->trackDurationMs($userId, (int)$row['file_id']) === null) {
			throw new NotFoundException();
		}
		return $row;
	}

	/**
	 * Nearest live bookmark on the same identity within ±MERGE_WINDOW_MS —
	 * portable range predicates only (no backticks, no dialect functions;
	 * nearest is chosen in PHP for exact deterministic ties).
	 *
	 * @return array<string, mixed>|null
	 */
	private function findMergeCandidate(string $userId, ?int $fileId, ?string $fingerprint, int $positionMs): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->gte('position_ms', $qb->createNamedParameter($positionMs - self::MERGE_WINDOW_MS, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->lte('position_ms', $qb->createNamedParameter($positionMs + self::MERGE_WINDOW_MS, \PDO::PARAM_INT)))
			->orderBy('position_ms', 'ASC')
			->addOrderBy('id', 'ASC');
		if ($fileId !== null) {
			$qb->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, \PDO::PARAM_INT)));
			$qb->andWhere($qb->expr()->isNull('fingerprint'));
		} else {
			$qb->andWhere($qb->expr()->eq('fingerprint', $qb->createNamedParameter((string)$fingerprint)));
			$qb->andWhere($qb->expr()->isNull('file_id'));
		}
		$result = $qb->executeQuery();
		$best = null;
		$bestDistance = null;
		while ($row = $result->fetch()) {
			$distance = abs((int)$row['position_ms'] - $positionMs);
			if ($bestDistance === null || $distance < $bestDistance) {
				$best = $row;
				$bestDistance = $distance;
			}
		}
		$result->closeCursor();
		return $best;
	}

	/**
	 * Track duration for a file_id bookmark; null when no ac_tracks row
	 * exists (track deleted / never indexed).
	 */
	private function trackDurationMs(string $userId, int $fileId): ?int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias('m.duration_ms', 'dur')
			->from('ac_tracks', 't')
			->leftJoin('t', 'ac_file_meta', 'm', $qb->expr()->eq('t.meta_id', 'm.id'))
			->where($qb->expr()->eq('t.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('t.file_id', $qb->createNamedParameter($fileId, \PDO::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		$duration = (int)($row['dur'] ?? 0);
		return max(0, $duration);
	}

	private function countLive(string $userId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))
			->from('ac_bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * Read-path row validation + projection. Returns null for rows the API
	 * must treat as absent (invalid identity, deleted track) — each skip is
	 * debug-logged per A-05. Position is clamped to the track duration.
	 *
	 * @param array<string, mixed> $row row from the joined list query
	 * @return array<string, mixed>|null
	 */
	private function rowToBookmark(array $row, string $userId): ?array
	{
		$hasFile = $row['file_id'] !== null;
		$hasFp = $row['fingerprint'] !== null;
		if ($hasFile === $hasFp) {
			$this->logger->debug('AudioCheck: skipping invalid-identity bookmark row', [
				'app' => 'audiocheck',
				'bookmarkId' => (int)$row['id'],
				'userId' => $userId,
			]);
			return null;
		}
		if ($hasFile && ($row['bm_track_id'] ?? null) === null) {
			// Lazy prune: the server track was deleted (UX-03-AC-5).
			$this->logger->debug('AudioCheck: skipping bookmark on deleted track', [
				'app' => 'audiocheck',
				'bookmarkId' => (int)$row['id'],
				'userId' => $userId,
			]);
			return null;
		}
		$durationMs = $row['bm_duration_ms'] !== null ? max(0, (int)$row['bm_duration_ms']) : null;
		return $this->formatRow($row, $durationMs);
	}

	/**
	 * Wire shape for every bookmark response. `note` is returned verbatim —
	 * the API never HTML-encodes (TH-03): every renderer escapes.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function formatRow(array $row, ?int $durationMs): array
	{
		$fileId = $row['file_id'] !== null ? (int)$row['file_id'] : null;
		$fingerprint = $row['fingerprint'] !== null ? (string)$row['fingerprint'] : null;
		return [
			'id' => (int)$row['id'],
			'clientUuid' => (string)$row['client_uuid'],
			'fileId' => $fileId,
			'fingerprint' => $fingerprint,
			'positionMs' => self::clampPositionMs((int)$row['position_ms'], $durationMs),
			'note' => $row['note'] !== null ? (string)$row['note'] : null,
			'durationMs' => $durationMs,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
			'deletedAt' => $row['deleted_at'] !== null ? (int)$row['deleted_at'] : null,
		];
	}
}
