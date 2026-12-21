<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Service;

use OCA\AudioCheck\Exception\InternalErrorException;
use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Util\CollectionIdentity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\IDBConnection;

/**
 * UX-02 / BE-02: per-user archive of finished collections.
 *
 * Rows are keyed by the canonical collection key the listings already return
 * (`Util\CollectionIdentity::key`); the decoded album/album_artist/kind are
 * stored alongside so the listing filters can LEFT JOIN without re-deriving
 * the key in SQL (decision 20261220-archive-filter-key-components). Clients
 * never supply the components — they are always decoded from the key at write
 * time, and a malformed key is rejected.
 *
 * The row is a label snapshot: it intentionally survives file deletions and
 * rescans so Restore/Cleanup stay possible (UX-02 lifecycle), and a rescan
 * that adds files to an archived collection keeps it archived because the
 * filter joins on the decoded identity, not file ids (UX-02-AC-8).
 */
class ArchiveService
{
	/** UX-02 cap: archive rows per user. */
	public const MAX_ARCHIVED_PER_USER = 20000;

	private const MAX_KEY_LENGTH = 512;
	private const MAX_LABEL_LENGTH = 255;

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Rows newest first, optionally narrowed to one kind.
	 *
	 * @return list<array{collectionKey:string,label:string,kind:string,archivedAt:int}>
	 */
	public function listArchived(string $userId, ?string $kind = null): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('collection_key', 'label', 'kind', 'archived_at')
			->from('ac_archived_collections')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('archived_at', 'DESC')
			->addOrderBy('id', 'DESC');
		if ($kind !== null && in_array($kind, [LibraryService::KIND_MUSIC, LibraryService::KIND_AUDIOBOOK], true)) {
			$qb->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)));
		}
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = $this->formatRow($row);
		}
		$result->closeCursor();
		return $rows;
	}

	/**
	 * Idempotent create: archiving an already-archived key returns the
	 * existing row with alreadyExisted=true. The label is a display snapshot
	 * taken at first archive time; the decoded kind always wins over anything
	 * a client sends (components are never accepted from clients).
	 *
	 * @return array{archived:array{collectionKey:string,label:string,kind:string,archivedAt:int},alreadyExisted:bool}
	 */
	public function archive(string $userId, string $collectionKey, ?string $label = null): array
	{
		$decoded = $this->decodeOrFail($collectionKey);
		// Canonical form: a padded/variant encoding of the same triple is the
		// same collection and must hit the same unique row.
		$canonicalKey = CollectionIdentity::key($decoded['album'], $decoded['albumArtist'], $decoded['kind']);
		$label = $this->normalizeLabel($label, $decoded['album']);

		$existing = $this->findRow($userId, $canonicalKey);
		if ($existing !== null) {
			return ['archived' => $this->formatRow($existing), 'alreadyExisted' => true];
		}
		if ($this->countForUser($userId) >= self::MAX_ARCHIVED_PER_USER) {
			throw new ValidationException('Archive limit reached.', 0, null, ['collectionKey' => 'limit_reached']);
		}

		$now = $this->timeFactory->getTime();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ac_archived_collections')
				->values([
					'user_id' => $qb->createNamedParameter($userId),
					'collection_key' => $qb->createNamedParameter($canonicalKey),
					'kind' => $qb->createNamedParameter($decoded['kind']),
					'label' => $qb->createNamedParameter($label),
					'archived_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
					'album' => $qb->createNamedParameter($decoded['album']),
					'album_artist' => $qb->createNamedParameter($decoded['albumArtist']),
				]);
			$qb->executeStatement();
		} catch (DBException $e) {
			// Two clients archiving the same book can race on the unique
			// (user_id, collection_key): the loser returns the winner's row.
			if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			$existing = $this->findRow($userId, $canonicalKey);
			if ($existing !== null) {
				return ['archived' => $this->formatRow($existing), 'alreadyExisted' => true];
			}
			throw $e;
		}

		$row = $this->findRow($userId, $canonicalKey);
		if ($row === null) {
			throw new InternalErrorException('Archive write failed after insert.');
		}
		return ['archived' => $this->formatRow($row), 'alreadyExisted' => false];
	}

	/**
	 * Idempotent restore: deleting a key that is not archived is a no-op.
	 *
	 * @return bool true when a row was actually removed
	 */
	public function restore(string $userId, string $collectionKey): bool
	{
		$decoded = $this->decodeOrFail($collectionKey);
		$canonicalKey = CollectionIdentity::key($decoded['album'], $decoded['albumArtist'], $decoded['kind']);
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_archived_collections')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('collection_key', $qb->createNamedParameter($canonicalKey)));
		return $qb->executeStatement() > 0;
	}

	public function isArchived(string $userId, string $collectionKey): bool
	{
		return $this->findRow($userId, $collectionKey) !== null;
	}

	public function countForUser(string $userId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'c'))
			->from('ac_archived_collections')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$count = (int)($result->fetch()['c'] ?? 0);
		$result->closeCursor();
		return $count;
	}

	/**
	 * GDPR erasure hook for UserDeletedListener (BE-11): every archive row of
	 * the deleted user goes away with the account.
	 */
	public function purgeUser(string $userId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ac_archived_collections')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	/**
	 * The key must decode into a well-formed triple; the kind roster is
	 * pinned to the two kinds collections can actually have. Components are
	 * never accepted from clients — a key that does not decode is a 422
	 * (invalid_input), not a 404: the entity itself may legitimately be gone
	 * while the archive row must stay writable.
	 *
	 * @return array{album:string,albumArtist:string,kind:string}
	 */
	private function decodeOrFail(string $collectionKey): array
	{
		$invalid = static fn (): ValidationException => new ValidationException(
			'Invalid collection key.',
			0,
			null,
			['collectionKey' => 'invalid'],
		);
		if ($collectionKey === '' || strlen($collectionKey) > self::MAX_KEY_LENGTH) {
			throw $invalid();
		}
		$decoded = CollectionIdentity::tryDecodeKey($collectionKey);
		if ($decoded === null) {
			throw $invalid();
		}
		if ($decoded['album'] === '' || !in_array($decoded['kind'], [LibraryService::KIND_MUSIC, LibraryService::KIND_AUDIOBOOK], true)) {
			throw $invalid();
		}
		return $decoded;
	}

	private function normalizeLabel(?string $label, string $album): string
	{
		$label = trim((string)$label);
		if ($label === '') {
			$label = $album;
		}
		return mb_substr($label, 0, self::MAX_LABEL_LENGTH);
	}

	/** @return array<string, mixed>|null */
	private function findRow(string $userId, string $collectionKey): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('collection_key', 'label', 'kind', 'archived_at')
			->from('ac_archived_collections')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('collection_key', $qb->createNamedParameter($collectionKey)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row !== false ? $row : null;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{collectionKey:string,label:string,kind:string,archivedAt:int}
	 */
	private function formatRow(array $row): array
	{
		return [
			'collectionKey' => (string)$row['collection_key'],
			'label' => (string)$row['label'],
			'kind' => (string)$row['kind'],
			'archivedAt' => (int)$row['archived_at'],
		];
	}
}
