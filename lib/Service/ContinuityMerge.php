<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Service;

/**
 * Pure validation + merge planners for continuity sync (SPEC IN-01 / BE-08).
 *
 * Mirrors the mobile contract exactly (mobile/audiocheck/src/continuity/
 * types.ts, payload.ts, merge.ts): the same allowlisted key sets, the same
 * fingerprint/uuid/sort-mode shapes, the same bounds, and the same LWW +
 * tombstone rules:
 *
 * - last writer wins on `client_updated_at` (`updatedAt` on the wire);
 * - a tie keeps the server copy;
 * - a client timestamp more than 5 min in the future loses to the server
 *   copy (clock-skew guard); for a not-yet-known entity the row is stored
 *   with the stamp clamped to server time so a poisoned timestamp cannot
 *   freeze the entity forever;
 * - a tombstone (`deletedAt`) is a high-water mark: an update that is not
 *   newer than the tombstone can never resurrect the entity;
 * - a conflict is flagged whenever both sides existed with different
 *   content, or a skewed/tombstone-blocked write was refused.
 *
 * Everything in this class is pure: no DB, no globals — unit-testable like
 * the mobile `merge.ts` planners.
 */
final class ContinuityMerge
{
	public const FINGERPRINT_PATTERN = '/^[0-9a-f]{64}$/';
	public const CLIENT_UUID_PATTERN = '/^[A-Za-z0-9._:-]{1,64}$/';

	public const PLAYLIST_NAME_MAX = 255;
	public const BOOKMARK_NOTE_MAX = 1000;
	public const SPEED_MIN = 50;
	public const SPEED_MAX = 400;

	/** 2^53-1 — the largest integer a JS client can represent exactly. */
	public const MAX_ABS_MS = 9007199254740991;

	/** Clock-skew window: client stamps beyond now+5 min lose (SPEC IN-01). */
	public const SKEW_MS = 300_000;

	/** Mirrors the server's accepted sort modes (mobile CONTINUITY_SORT_MODES). */
	public const SORT_MODES = ['manual', 'name', 'name_desc', 'track', 'track_desc'];

	/**
	 * Approximate stored-bytes weights for the 2 MiB per-user metadata cap.
	 * A progress row is a 64-char fingerprint plus ~30 bytes of numerics;
	 * the weight must keep MAX_PROGRESS_ROWS rows under the byte cap so a
	 * byte-neutral update cannot trip the budget once the row cap is hit.
	 */
	public const BYTES_PROGRESS_ROW = 96;
	public const BYTES_PLAYLIST_BASE = 132;
	public const BYTES_PLAYLIST_ITEM = 76;
	public const BYTES_BOOKMARK_BASE = 140;

	private const PROGRESS_KEYS = ['fingerprint', 'positionMs', 'durationMs', 'playbackSpeed', 'finished', 'updatedAt'];
	private const PLAYLIST_KEYS = ['clientUuid', 'name', 'sortMode', 'itemFingerprints', 'createdAt', 'updatedAt', 'deletedAt'];
	private const BOOKMARK_KEYS = ['fingerprint', 'positionMs', 'note', 'createdAt', 'updatedAt', 'deletedAt'];

	/**
	 * Extract the batch list for one entity kind. The top-level object must
	 * contain exactly the entity key — unknown top-level fields are rejected
	 * (TH-07: strict allowlist, unknown-key rejection).
	 *
	 * @param array<string, mixed> $body
	 * @return list<mixed>
	 * @throws \InvalidArgumentException carried as fields for the caller
	 */
	public static function extractRows(array $body, string $key, int $max, string &$error): array
	{
		$error = '';
		if (!array_key_exists($key, $body)) {
			$error = 'missing_batch';
			return [];
		}
		$extra = array_diff(array_keys($body), [$key]);
		if ($extra !== []) {
			$error = 'unexpected_keys';
			return [];
		}
		$rows = $body[$key];
		if (!is_array($rows) || !array_is_list($rows)) {
			$error = 'not_a_list';
			return [];
		}
		if (count($rows) > $max) {
			$error = 'batch_too_large';
			return [];
		}
		return $rows;
	}

	/**
	 * Validate + normalize a batch of progress rows. Every invalid row adds a
	 * `progress[i].field => code` entry to $errors; valid rows are normalized
	 * (ints cast, finished → bool, speed clamped to the shared range).
	 *
	 * @param list<mixed> $rows
	 * @param array<string, string> $errors
	 * @return list<array{fingerprint:string,positionMs:int,durationMs:int,playbackSpeed:int,finished:bool,updatedAt:int}>
	 */
	public static function validateProgressRows(array $rows, array &$errors): array
	{
		$clean = [];
		foreach ($rows as $i => $row) {
			$path = "progress[$i]";
			if (!self::exactKeys($row, self::PROGRESS_KEYS, $path, $errors)) {
				continue;
			}
			/** @var array<string, mixed> $row */
			$fingerprint = self::fingerprint($row['fingerprint'], $path, 'fingerprint', $errors);
			$positionMs = self::intField($row['positionMs'], 0, $path, 'positionMs', $errors);
			$durationMs = self::intField($row['durationMs'], 0, $path, 'durationMs', $errors);
			$speed = self::intField($row['playbackSpeed'], 1, $path, 'playbackSpeed', $errors);
			$finished = self::boolField($row['finished'], $path, 'finished', $errors);
			$updatedAt = self::intField($row['updatedAt'], 1, $path, 'updatedAt', $errors);
			if ($fingerprint === null || $finished === null) {
				continue;
			}
			$clean[] = [
				'fingerprint' => $fingerprint,
				'positionMs' => $positionMs,
				'durationMs' => $durationMs,
				'playbackSpeed' => max(self::SPEED_MIN, min(self::SPEED_MAX, $speed)),
				'finished' => $finished,
				'updatedAt' => $updatedAt,
			];
		}
		return $clean;
	}

	/**
	 * Validate + normalize a batch of playlist rows (incl. tombstones).
	 *
	 * @param list<mixed> $rows
	 * @param array<string, string> $errors
	 * @return list<array{clientUuid:string,name:string,sortMode:string,itemFingerprints:list<string>,createdAt:int,updatedAt:int,deletedAt:?int}>
	 */
	public static function validatePlaylistRows(array $rows, array &$errors): array
	{
		$clean = [];
		foreach ($rows as $i => $row) {
			$path = "playlists[$i]";
			if (!self::exactKeys($row, self::PLAYLIST_KEYS, $path, $errors)) {
				continue;
			}
			/** @var array<string, mixed> $row */
			$uuid = $row['clientUuid'];
			if (!is_string($uuid) || !preg_match(self::CLIENT_UUID_PATTERN, $uuid)) {
				$errors["$path.clientUuid"] = 'client_uuid_invalid';
				continue;
			}
			$name = self::boundedText($row['name'], self::PLAYLIST_NAME_MAX, $path, 'name', 'name_too_long', $errors);
			$sortMode = $row['sortMode'];
			if (!is_string($sortMode) || !in_array($sortMode, self::SORT_MODES, true)) {
				$errors["$path.sortMode"] = 'sort_mode_invalid';
				$sortMode = null;
			}
			$items = $row['itemFingerprints'];
			$itemClean = [];
			if (!is_array($items) || !array_is_list($items)) {
				$errors["$path.itemFingerprints"] = 'items_invalid';
			} else {
				foreach ($items as $j => $fp) {
					if (!is_string($fp) || !preg_match(self::FINGERPRINT_PATTERN, $fp)) {
						$errors["$path.itemFingerprints[$j]"] = 'fingerprint_invalid';
						continue;
					}
					$itemClean[] = $fp;
				}
			}
			$createdAt = self::intField($row['createdAt'], 0, $path, 'createdAt', $errors);
			$updatedAt = self::intField($row['updatedAt'], 1, $path, 'updatedAt', $errors);
			$deletedAt = self::nullableIntField($row['deletedAt'], $path, 'deletedAt', $errors);
			if ($name === null || $sortMode === null || $deletedAt === false) {
				continue;
			}
			$clean[] = [
				'clientUuid' => $uuid,
				'name' => $name,
				'sortMode' => $sortMode,
				'itemFingerprints' => $itemClean,
				'createdAt' => $createdAt,
				'updatedAt' => $updatedAt,
				'deletedAt' => $deletedAt,
			];
		}
		return $clean;
	}

	/**
	 * Validate + normalize a batch of bookmark rows (incl. tombstones).
	 *
	 * @param list<mixed> $rows
	 * @param array<string, string> $errors
	 * @return list<array{fingerprint:string,positionMs:int,note:string,createdAt:int,updatedAt:int,deletedAt:?int}>
	 */
	public static function validateBookmarkRows(array $rows, array &$errors): array
	{
		$clean = [];
		foreach ($rows as $i => $row) {
			$path = "bookmarks[$i]";
			if (!self::exactKeys($row, self::BOOKMARK_KEYS, $path, $errors)) {
				continue;
			}
			/** @var array<string, mixed> $row */
			$fingerprint = self::fingerprint($row['fingerprint'], $path, 'fingerprint', $errors);
			$positionMs = self::intField($row['positionMs'], 0, $path, 'positionMs', $errors);
			$note = self::boundedText($row['note'], self::BOOKMARK_NOTE_MAX, $path, 'note', 'note_too_long', $errors);
			$createdAt = self::intField($row['createdAt'], 0, $path, 'createdAt', $errors);
			$updatedAt = self::intField($row['updatedAt'], 1, $path, 'updatedAt', $errors);
			$deletedAt = self::nullableIntField($row['deletedAt'], $path, 'deletedAt', $errors);
			if ($fingerprint === null || $note === null || $deletedAt === false) {
				continue;
			}
			$clean[] = [
				'fingerprint' => $fingerprint,
				'positionMs' => $positionMs,
				'note' => $note,
				'createdAt' => $createdAt,
				'updatedAt' => $updatedAt,
				'deletedAt' => $deletedAt,
			];
		}
		return $clean;
	}

	// ── Merge planners ──────────────────────────────────────────────────

	/**
	 * Merge incoming progress rows into the stored map (keyed by fingerprint).
	 *
	 * @param array<string, array<string, mixed>> $existing normalized stored rows (+id)
	 * @param list<array<string, mixed>> $incoming validated rows
	 * @return list<array{key:string, write:bool, row:array<string, mixed>, conflict:bool}>
	 *         `row` is the authoritative stored row after the merge; `write`
	 *         marks rows the caller must persist.
	 */
	public static function planProgress(array $existing, array $incoming, int $nowMs): array
	{
		$plan = [];
		foreach ($incoming as $row) {
			$key = $row['fingerprint'];
			$old = $existing[$key] ?? null;
			[$write, $winner, $conflict] = self::decide(
				$old,
				$row['updatedAt'],
				null,
				$nowMs,
				static fn (): bool => self::progressDiffers($old, $row),
				static function (int $stamp) use ($row, $old): array {
					return $row + ['id' => $old['id'] ?? null];
				},
			);
			$plan[] = ['key' => $key, 'write' => $write, 'row' => $winner, 'conflict' => $conflict];
			if ($write) {
				$existing[$key] = $winner;
			}
		}
		return $plan;
	}

	/**
	 * Merge incoming playlist rows (incl. tombstones) into the stored map
	 * (keyed by clientUuid). Winning items replace the stored list as a whole.
	 *
	 * @param array<string, array<string, mixed>> $existing normalized stored rows (+id)
	 * @param list<array<string, mixed>> $incoming validated rows
	 * @return list<array{key:string, write:bool, row:array<string, mixed>, conflict:bool}>
	 */
	public static function planPlaylists(array $existing, array $incoming, int $nowMs): array
	{
		$plan = [];
		foreach ($incoming as $row) {
			$key = $row['clientUuid'];
			$old = $existing[$key] ?? null;
			[$write, $winner, $conflict] = self::decide(
				$old,
				$row['updatedAt'],
				$row['deletedAt'],
				$nowMs,
				static fn (): bool => self::playlistDiffers($old, $row),
				static function (int $stamp) use ($row, $old): array {
					if ($row['deletedAt'] !== null) {
						// Tombstone: keep the name/created for storage hygiene,
						// empty the items — a delete carries no content back.
						return [
							'clientUuid' => $row['clientUuid'],
							'name' => $old['name'] ?? '',
							'sortMode' => $old['sortMode'] ?? 'manual',
							'itemFingerprints' => [],
							'createdAt' => $old['createdAt'] ?? $stamp,
							'updatedAt' => $stamp,
							'deletedAt' => $stamp,
							'id' => $old['id'] ?? null,
						];
					}
					return $row + ['id' => $old['id'] ?? null];
				},
			);
			$plan[] = ['key' => $key, 'write' => $write, 'row' => $winner, 'conflict' => $conflict];
			if ($write) {
				$existing[$key] = $winner;
			}
		}
		return $plan;
	}

	/**
	 * Merge incoming bookmark rows (incl. tombstones) into the stored map
	 * (keyed by fingerprint:positionMs).
	 *
	 * @param array<string, array<string, mixed>> $existing normalized stored rows (+id)
	 * @param list<array<string, mixed>> $incoming validated rows
	 * @return list<array{key:string, write:bool, row:array<string, mixed>, conflict:bool}>
	 */
	public static function planBookmarks(array $existing, array $incoming, int $nowMs): array
	{
		$plan = [];
		foreach ($incoming as $row) {
			$key = self::bookmarkKey($row['fingerprint'], $row['positionMs']);
			$old = $existing[$key] ?? null;
			[$write, $winner, $conflict] = self::decide(
				$old,
				$row['updatedAt'],
				$row['deletedAt'],
				$nowMs,
				static fn (): bool => self::bookmarkDiffers($old, $row),
				static function (int $stamp) use ($row, $old): array {
					if ($row['deletedAt'] !== null) {
						// Tombstone: `+` keeps the incoming updatedAt/deletedAt,
						// so the effective stamp is assigned explicitly.
						return array_merge($row, [
							'note' => $old['note'] ?? '',
							'createdAt' => $old['createdAt'] ?? $stamp,
							'updatedAt' => $stamp,
							'deletedAt' => $stamp,
							'id' => $old['id'] ?? null,
						]);
					}
					return $row + ['id' => $old['id'] ?? null];
				},
			);
			$plan[] = ['key' => $key, 'write' => $write, 'row' => $winner, 'conflict' => $conflict];
			if ($write) {
				$existing[$key] = $winner;
			}
		}
		return $plan;
	}

	public static function bookmarkKey(string $fingerprint, int $positionMs): string
	{
		return $fingerprint . ':' . $positionMs;
	}

	// ── Merge decision core ─────────────────────────────────────────────

	/**
	 * Shared LWW + tombstone + skew decision.
	 *
	 * @param array<string, mixed>|null $old stored row (normalized) or null
	 * @param callable():bool $differs content-difference probe (only called when needed)
	 * @param callable(int):array<string, mixed> $buildWinner builds the stored winner row from the effective stamp
	 * @return array{0:bool, 1:array<string, mixed>, 2:bool} [write, winnerRow, conflict]
	 */
	private static function decide(?array $old, int $updatedAt, ?int $deletedAt, int $nowMs, callable $differs, callable $buildWinner): array
	{
		$stamp = $deletedAt !== null ? max($deletedAt, $updatedAt) : $updatedAt;

		if ($old === null) {
			if ($stamp > $nowMs + self::SKEW_MS) {
				// Skewed write for a not-yet-known entity: store it clamped to
				// server time so a far-future stamp cannot freeze the entity,
				// and tell the client a conflict was resolved (SPEC IN-01).
				$winner = $buildWinner($nowMs);
				$winner['updatedAt'] = $nowMs;
				if ($deletedAt !== null) {
					$winner['deletedAt'] = $nowMs;
				}
				return [true, $winner, true];
			}
			return [true, $buildWinner($stamp), false];
		}

		$oldDeleted = $old['deletedAt'] ?? null;
		$oldStamp = max((int)$old['updatedAt'], (int)($oldDeleted ?? 0));

		if ($stamp > $nowMs + self::SKEW_MS) {
			return [false, $old, true];
		}
		if ($deletedAt !== null) {
			if ($stamp > $oldStamp) {
				return [true, $buildWinner($stamp), false];
			}
			// An older/equal tombstone loses; a live winner counts a conflict
			// (the client tried to delete a newer live entity).
			return [false, $old, $oldDeleted === null || self::tombstoneDiffers($old, $stamp)];
		}
		if ($oldDeleted !== null && $updatedAt <= $oldDeleted) {
			return [false, $old, true];
		}
		if ($updatedAt > (int)$old['updatedAt']) {
			return [true, $buildWinner($stamp), false];
		}
		if ($updatedAt === (int)$old['updatedAt']) {
			return [false, $old, $differs()];
		}
		return [false, $old, $differs()];
	}

	private static function progressDiffers(?array $old, array $row): bool
	{
		if ($old === null) {
			return false;
		}
		return (int)$old['positionMs'] !== (int)$row['positionMs']
			|| (int)$old['durationMs'] !== (int)$row['durationMs']
			|| (int)$old['playbackSpeed'] !== (int)$row['playbackSpeed']
			|| (bool)$old['finished'] !== (bool)$row['finished'];
	}

	private static function playlistDiffers(?array $old, array $row): bool
	{
		if ($old === null) {
			return false;
		}
		if (($old['deletedAt'] ?? null) !== $row['deletedAt']) {
			return true;
		}
		return $old['name'] !== $row['name']
			|| $old['sortMode'] !== $row['sortMode']
			|| $old['itemFingerprints'] !== $row['itemFingerprints'];
	}

	private static function bookmarkDiffers(?array $old, array $row): bool
	{
		if ($old === null) {
			return false;
		}
		if (($old['deletedAt'] ?? null) !== $row['deletedAt']) {
			return true;
		}
		return ($old['note'] ?? '') !== $row['note'];
	}

	private static function tombstoneDiffers(array $old, int $stamp): bool
	{
		return (int)($old['deletedAt'] ?? 0) !== $stamp;
	}

	// ── Validation helpers ──────────────────────────────────────────────

	/**
	 * @param array<string, string> $errors
	 */
	private static function exactKeys(mixed $row, array $allowed, string $path, array &$errors): bool
	{
		if (!is_array($row)) {
			$errors[$path] = 'row_invalid';
			return false;
		}
		$keys = array_keys($row);
		if ($keys !== $allowed && (count($keys) !== count($allowed) || array_diff($keys, $allowed) !== [] || array_diff($allowed, $keys) !== [])) {
			$errors["$path"] = 'keys_invalid';
			return false;
		}
		return true;
	}

	/** @param array<string, string> $errors */
	private static function fingerprint(mixed $value, string $path, string $field, array &$errors): ?string
	{
		if (!is_string($value) || !preg_match(self::FINGERPRINT_PATTERN, $value)) {
			$errors["$path.$field"] = 'fingerprint_invalid';
			return null;
		}
		return $value;
	}

	/** @param array<string, string> $errors */
	private static function intField(mixed $value, int $min, string $path, string $field, array &$errors): int
	{
		if (is_int($value)) {
			$v = $value;
		} elseif (is_float($value) && is_finite($value) && floor($value) === $value) {
			$v = (int)$value;
		} else {
			$errors["$path.$field"] = 'number_invalid';
			return $min;
		}
		if ($v < $min || $v > self::MAX_ABS_MS) {
			$errors["$path.$field"] = 'number_invalid';
			return $min;
		}
		return $v;
	}

	/** @param array<string, string> $errors */
	private static function nullableIntField(mixed $value, string $path, string $field, array &$errors): int|null|false
	{
		if ($value === null) {
			return null;
		}
		if (is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value)) {
			$v = (int)$value;
			if ($v >= 1 && $v <= self::MAX_ABS_MS) {
				return $v;
			}
		}
		$errors["$path.$field"] = 'number_invalid';
		return false;
	}

	/** @param array<string, string> $errors */
	private static function boolField(mixed $value, string $path, string $field, array &$errors): ?bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if ($value === 0 || $value === 1) {
			return $value === 1;
		}
		$errors["$path.$field"] = 'boolean_invalid';
		return null;
	}

	/**
	 * @param array<string, string> $errors
	 */
	private static function boundedText(mixed $value, int $max, string $path, string $field, string $code, array &$errors): ?string
	{
		if (!is_string($value)) {
			$errors["$path.$field"] = 'number_invalid';
			return null;
		}
		$text = trim($value);
		if (mb_strlen($text) > $max) {
			$errors["$path.$field"] = $code;
			return null;
		}
		return $text;
	}
}
