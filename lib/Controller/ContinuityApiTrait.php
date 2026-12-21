<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Controller;

use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\ContinuityService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;

/**
 * Continuity sync endpoints (SPEC IN-01 / BE-08), hosted by ApiController
 * (`use ContinuityApiTrait;`) so route names stay `api#…`.
 *
 * Host contract — the using controller MUST provide (all already exist on
 * ApiController):
 *   - `$this->safe(callable)`     — uniform error-envelope wrapper
 *   - `$this->request`            — IRequest
 *   - `$this->rateLimit`          — RateLimitService
 *   - `$this->continuity`         — ContinuityService (ctor-promoted)
 *
 * Wire contract (mobile src/api/continuity.ts):
 *   GET    /api/continuity                    → {enabled, serverTime, progress[], playlists[], bookmarks[]}
 *   PUT    /api/continuity/progress           → {progress: winningRows[]}
 *   PUT    /api/continuity/playlists          → {playlists: winningRows[]}
 *   PUT    /api/continuity/bookmarks          → {bookmarks: winningRows[]}
 *   DELETE /api/continuity/playlists/{uuid}   → tombstone
 *   DELETE /api/continuity                    → erase all continuity data
 *
 * Session + app-password auth comes from ApiController's existing pipeline;
 * mutations keep CSRF enforced (no NoCSRFRequired) per BE-10; every route is
 * capped at 30 requests/minute/user (SPEC IN-01 caps).
 */
trait ContinuityApiTrait
{
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getContinuity(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'continuity', 30, 60);
			return $this->continuity->getSnapshot($userId);
		});
	}

	#[NoAdminRequired]
	public function syncContinuityProgress(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'continuity', 30, 60);
			return ['progress' => $this->continuity->syncProgress($userId, $this->continuityJsonBody())];
		});
	}

	#[NoAdminRequired]
	public function syncContinuityPlaylists(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'continuity', 30, 60);
			return ['playlists' => $this->continuity->syncPlaylists($userId, $this->continuityJsonBody())];
		});
	}

	#[NoAdminRequired]
	public function syncContinuityBookmarks(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'continuity', 30, 60);
			return ['bookmarks' => $this->continuity->syncBookmarks($userId, $this->continuityJsonBody())];
		});
	}

	#[NoAdminRequired]
	public function deleteContinuityPlaylist(string $clientUuid): JSONResponse
	{
		return $this->safe(function (string $userId) use ($clientUuid): array {
			$this->rateLimit->assertAllowed($userId, 'continuity', 30, 60);
			$this->continuity->deletePlaylist($userId, $clientUuid);
			return [];
		});
	}

	/**
	 * Opt-out erasure ("Delete synced data", IN-01-AC-6). Deliberately NOT
	 * gated on the opt-in flag: the mobile flow turns the pref off first and
	 * then calls this — gating it would make the delete path unreachable.
	 */
	#[NoAdminRequired]
	public function deleteContinuity(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'continuity', 30, 60);
			$this->continuity->deleteAll($userId);
			return [];
		});
	}

	/**
	 * Bounded JSON body for continuity mutations: 1 MiB per request
	 * (SPEC IN-01 caps), object-only, depth-bounded decode.
	 *
	 * Reads php://input itself (re-readable for JSON bodies) instead of
	 * reusing the host's getJsonBody() so the byte cap is enforced before
	 * the payload is parsed.
	 *
	 * @return array<string, mixed>
	 */
	private function continuityJsonBody(): array
	{
		$declared = $this->request->getHeader('Content-Length');
		if ($declared !== '' && (int)$declared > ContinuityService::MAX_REQUEST_BYTES) {
			throw new ValidationException('Continuity request exceeds the size limit.');
		}
		$raw = file_get_contents('php://input');
		if ($raw === false || trim($raw) === '') {
			return [];
		}
		if (strlen($raw) > ContinuityService::MAX_REQUEST_BYTES) {
			throw new ValidationException('Continuity request exceeds the size limit.');
		}
		try {
			$data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new ValidationException('Invalid JSON body.');
		}
		// A JSON list is rejected; an empty array may be `{}` or `[]` — either
		// way the entity-key check downstream returns the same 422.
		if (!is_array($data) || ($data !== [] && array_is_list($data))) {
			throw new ValidationException('Continuity payload must be a JSON object.');
		}
		return $data;
	}
}
