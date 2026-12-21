<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Controller;

use OCA\AudioCheck\Exception\ValidationException;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;

/**
 * UX-03 / BE-15 — bookmark API endpoints for ApiController.
 *
 * ApiController `use`s this trait so routes stay `api#…`. Depends on host
 * members: $this->request, $this->safe(), $this->getJsonBody(),
 * $this->rateLimit, $this->bookmarks (Service\BookmarkService ctor dep).
 *
 * Auth: session + app password via AccessControlService::currentUserId()
 * inside safe(); AppAccessMiddleware gates the app door.
 * CSRF: mutations carry no NoCSRFRequired (token required); the read route
 * opts out like every other GET.
 * Rate limit (BE-10): bookmarks_read 120/60s, bookmarks_write 60/60s.
 * Ownership: service-level findValidRow collapses missing/foreign/tombstoned
 * to the single uniform 404 body (api-security §1, UX-03-AC-4).
 */
trait BookmarkApiTrait
{
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function listBookmarks(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'bookmarks_read', 120, 60);
			$params = $this->request->getParams();
			$fileId = null;
			if (array_key_exists('fileId', $params) && $params['fileId'] !== null && $params['fileId'] !== '') {
				if (!is_int($params['fileId']) && !(is_string($params['fileId']) && preg_match('/^\d+$/', $params['fileId']))) {
					throw new ValidationException('Invalid bookmark filter.', 0, null, ['fileId' => 'Invalid file id.']);
				}
				$fileId = (int)$params['fileId'];
			}
			$fingerprint = isset($params['fingerprint']) && is_string($params['fingerprint']) && $params['fingerprint'] !== ''
				? $params['fingerprint']
				: null;
			return ['bookmarks' => $this->bookmarks->listBookmarks($userId, $fileId, $fingerprint)];
		});
	}

	#[NoAdminRequired]
	public function createBookmark(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'bookmarks_write', 60, 60);
			$body = $this->getJsonBody();

			$clientUuid = isset($body['clientUuid']) && is_string($body['clientUuid']) ? $body['clientUuid'] : null;
			if ($clientUuid === null) {
				throw new ValidationException('A client UUID is required.', 0, null, ['clientUuid' => 'A client UUID is required.']);
			}
			$fileId = $this->bookmarkIntParam($body, 'fileId');
			if ($fileId === null) {
				throw new ValidationException('A valid fileId is required.', 0, null, ['fileId' => 'A valid fileId is required.']);
			}
			$positionMs = $this->bookmarkIntParam($body, 'positionMs');
			if ($positionMs === null) {
				throw new ValidationException('A position is required.', 0, null, ['positionMs' => 'A position is required.']);
			}
			$note = array_key_exists('note', $body) ? $this->bookmarkNoteParam($body) : null;
			// REST is the server-track surface: fingerprint rows arrive only
			// via the opt-in continuity batch route (IN-01).
			return ['bookmark' => $this->bookmarks->createBookmark($userId, $fileId, null, $positionMs, $note, $clientUuid)];
		});
	}

	#[NoAdminRequired]
	public function updateBookmark(int $id): JSONResponse
	{
		return $this->safe(function (string $userId) use ($id): array {
			$this->rateLimit->assertAllowed($userId, 'bookmarks_write', 60, 60);
			$body = $this->getJsonBody();
			return ['bookmark' => $this->bookmarks->updateBookmark(
				$userId,
				$id,
				$this->bookmarkIntParam($body, 'positionMs'),
				array_key_exists('note', $body) ? $this->bookmarkNoteParam($body) : null,
			)];
		});
	}

	#[NoAdminRequired]
	public function deleteBookmark(int $id): JSONResponse
	{
		return $this->safe(function (string $userId) use ($id): array {
			$this->rateLimit->assertAllowed($userId, 'bookmarks_write', 60, 60);
			return ['bookmark' => $this->bookmarks->deleteBookmark($userId, $id)];
		});
	}

	/**
	 * Request-boundary integer coercion (api-security §7 strict ids):
	 * accepts ints and digit-strings; anything else → 422, never a silent
	 * `(int)` cast that forges an id.
	 *
	 * @param array<string, mixed> $body
	 */
	private function bookmarkIntParam(array $body, string $key): ?int
	{
		if (!array_key_exists($key, $body) || $body[$key] === null) {
			return null;
		}
		$value = $body[$key];
		if (is_int($value)) {
			return $value;
		}
		if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
			return (int)$value;
		}
		throw new ValidationException('Invalid value.', 0, null, [$key => 'A whole number is required.']);
	}

	/**
	 * Note param: absent is handled by the caller; present-but-null clears
	 * the note ('' → stored NULL), a string is kept, anything else → 422.
	 *
	 * @param array<string, mixed> $body
	 */
	private function bookmarkNoteParam(array $body): ?string
	{
		$value = $body['note'] ?? null;
		if ($value === null) {
			return '';
		}
		if (!is_string($value)) {
			throw new ValidationException('Invalid value.', 0, null, ['note' => 'A string is required.']);
		}
		return $value;
	}
}
