<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Util;

use OCA\AudioCheck\Exception\ValidationException;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Single home for the collection identity used by listings, facets,
 * continue-listening and the archive (BE-02, decision
 * 20261220-archive-filter-key-components).
 *
 * A collection is identified by (album, albumArtist, kind) where each part is
 * the *effective* value the listings compute — folder-grouped libraries and
 * per-library content-kind overrides included. The collection key is the
 * base64url encoding of the NUL-joined triple; because the key cannot be
 * re-derived portably in SQL, archive rows store the decoded components and
 * listings LEFT JOIN on these expressions.
 */
final class CollectionIdentity
{
	/** Archive listing filter modes (query param `archived`). */
	public const ARCHIVED_EXCLUDE = 'exclude';
	public const ARCHIVED_ONLY = 'only';
	public const ARCHIVED_INCLUDE = 'include';

	public const ARCHIVE_TABLE = 'ac_archived_collections';

	private function __construct()
	{
	}

	/**
	 * Canonical collection key — the same string the listings return.
	 * Never re-derive this in SQL or in a client.
	 */
	public static function key(string $album, string $albumArtist, string $kind): string
	{
		return rtrim(strtr(base64_encode($album . "\0" . $albumArtist . "\0" . $kind), '+/', '-_'), '=');
	}

	/**
	 * Decode a collection key into its components, or null when malformed.
	 * Callers decide the exception: entity reads map null to the uniform 404,
	 * the archive write path maps it to a 422 validation error.
	 *
	 * @return array{album:string,albumArtist:string,kind:string}|null
	 */
	public static function tryDecodeKey(string $key): ?array
	{
		$pad = strlen($key) % 4;
		if ($pad > 0) {
			$key .= str_repeat('=', 4 - $pad);
		}
		$decoded = base64_decode(strtr($key, '-_', '+/'), true);
		if ($decoded === false) {
			return null;
		}
		$parts = explode("\0", $decoded, 3);
		if (count($parts) < 3) {
			return null;
		}
		return ['album' => $parts[0], 'albumArtist' => $parts[1], 'kind' => $parts[2]];
	}

	/**
	 * Normalize the `archived` listing parameter. Absent means exclude (the
	 * spec default); anything outside the roster is invalid input (422), the
	 * same convention as every other invalid API value.
	 */
	public static function normalizeArchivedFilter(mixed $raw): string
	{
		if ($raw === null || $raw === '') {
			return self::ARCHIVED_EXCLUDE;
		}
		if (is_string($raw) && in_array($raw, [self::ARCHIVED_EXCLUDE, self::ARCHIVED_ONLY, self::ARCHIVED_INCLUDE], true)) {
			return $raw;
		}
		throw new ValidationException('Invalid archived filter.', 0, null, ['archived' => 'invalid_value']);
	}

	/**
	 * Effective album expression (group_by_folder libraries: the scanned
	 * book folder wins; otherwise metadata album → title → file name).
	 */
	public static function effectiveAlbumSql(string $trackAlias = 't', string $metaAlias = 'm', string $libraryAlias = 'lib'): string
	{
		return "CASE WHEN {$libraryAlias}.group_by_folder = 1 AND NULLIF({$trackAlias}.collection_folder, '') IS NOT NULL THEN {$trackAlias}.collection_folder ELSE COALESCE(NULLIF({$metaAlias}.album, ''), NULLIF({$metaAlias}.title, ''), {$trackAlias}.file_name) END";
	}

	public static function effectiveAlbumArtistSql(string $metaAlias = 'm'): string
	{
		return "COALESCE(NULLIF({$metaAlias}.album_artist, ''), NULLIF({$metaAlias}.artist, ''), '')";
	}

	public static function effectiveAlbumNormSql(string $trackAlias = 't', string $metaAlias = 'm'): string
	{
		return "COALESCE(NULLIF({$metaAlias}.album_norm, ''), NULLIF({$metaAlias}.title_norm, ''), {$trackAlias}.file_name_norm)";
	}

	public static function effectiveAlbumArtistNormSql(string $metaAlias = 'm'): string
	{
		return "COALESCE(NULLIF({$metaAlias}.album_artist_norm, ''), NULLIF({$metaAlias}.artist_norm, ''), '')";
	}

	/**
	 * Effective kind expression (per-library content-kind override beats
	 * the scanned metadata kind).
	 */
	public static function effectiveKindSql(string $metaAlias = 'm', string $libraryAlias = 'lib'): string
	{
		return "CASE WHEN {$libraryAlias}.content_kind IN ('music','audiobook') THEN {$libraryAlias}.content_kind ELSE COALESCE({$metaAlias}.kind, 'music') END";
	}

	/**
	 * LEFT JOIN ac_archived_collections on the decoded identity columns.
	 * After this join, `{$archiveAlias}.id IS NULL` means "not archived" and
	 * `IS NOT NULL` means "archived".
	 *
	 * At most one archive row can match per (user, triple): the collection
	 * key is injective on its decoded parts and (user_id, collection_key) is
	 * unique, so the join can never duplicate listing rows — even inside the
	 * GROUP BY collection query.
	 *
	 * The caller must have joined $metaAlias (ac_file_meta) and $libraryAlias
	 * (ac_libraries) reachable from $trackAlias.
	 */
	public static function leftJoinArchived(
		IQueryBuilder $qb,
		string $userId,
		string $trackAlias = 't',
		string $metaAlias = 'm',
		string $libraryAlias = 'lib',
		string $archiveAlias = 'ac_arch',
	): void {
		$qb->leftJoin($trackAlias, self::ARCHIVE_TABLE, $archiveAlias, $qb->expr()->andX(
			$qb->expr()->eq($archiveAlias . '.user_id', $qb->createNamedParameter($userId)),
			$qb->expr()->eq($archiveAlias . '.album', $qb->createFunction(self::effectiveAlbumSql($trackAlias, $metaAlias, $libraryAlias))),
			$qb->expr()->eq($archiveAlias . '.album_artist', $qb->createFunction(self::effectiveAlbumArtistSql($metaAlias))),
			$qb->expr()->eq($archiveAlias . '.kind', $qb->createFunction(self::effectiveKindSql($metaAlias, $libraryAlias))),
		));
	}
}
