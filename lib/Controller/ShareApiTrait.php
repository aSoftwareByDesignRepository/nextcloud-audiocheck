<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Controller;

use OCA\AudioCheck\Service\PlaylistShareService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Share\IShare;

/**
 * IN-05 / BE-07: playlist-share endpoints of ApiController.
 *
 * ApiController does `use ShareApiTrait;` so the route names stay `api#…`.
 * The trait relies on the controller's own members — `$this->safe()`,
 * `$this->getJsonBody()`, `$this->request`, `$this->rateLimit`,
 * `$this->playlists` — plus two ctor deps the wiring spec adds:
 * `PlaylistShareService $shares` and
 * `\OCP\Collaboration\Collaborators\ISearch $collaboratorSearch`.
 *
 * CSRF: mutations omit #[NoCSRFRequired] so the framework CSRF check applies
 * (412/403, no state change — IN-05-AC-7). Share mutations are rate-limited
 * to 10/min per user (TH-04).
 */
trait ShareApiTrait
{
	/** api#listPlaylistShares — GET /api/playlists/{id}/shares (owner only). */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function listPlaylistShares(int $id): JSONResponse
	{
		return $this->safe(function (string $userId) use ($id): array {
			$params = $this->request->getParams();
			return $this->shares->listShares(
				$userId,
				$id,
				isset($params['page']) ? (int)$params['page'] : 1,
				isset($params['limit']) ? (int)$params['limit'] : PlaylistShareService::DEFAULT_PAGE_SIZE,
			);
		});
	}

	/** api#createPlaylistShare — POST /api/playlists/{id}/shares (owner only, idempotent upsert). */
	#[NoAdminRequired]
	public function createPlaylistShare(int $id): JSONResponse
	{
		return $this->safe(function (string $userId) use ($id): array {
			$this->rateLimit->assertAllowed($userId, 'share_mutation', 10, 60);
			$body = $this->getJsonBody();
			return ['share' => $this->shares->upsertShare(
				$userId,
				$id,
				is_string($body['shareType'] ?? null) ? (string)$body['shareType'] : '',
				is_string($body['shareWith'] ?? null) ? (string)$body['shareWith'] : '',
				$this->sharePermissionFromBody($body),
			)];
		});
	}

	/** api#updatePlaylistShare — PUT /api/playlists/{id}/shares/{shareId} (owner only). */
	#[NoAdminRequired]
	public function updatePlaylistShare(int $id, int $shareId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($id, $shareId): array {
			$this->rateLimit->assertAllowed($userId, 'share_mutation', 10, 60);
			$body = $this->getJsonBody();
			return ['share' => $this->shares->updateSharePermission(
				$userId,
				$id,
				$shareId,
				$this->sharePermissionFromBody($body, false),
			)];
		});
	}

	/** api#deletePlaylistShare — DELETE /api/playlists/{id}/shares/{shareId} (owner only). */
	#[NoAdminRequired]
	public function deletePlaylistShare(int $id, int $shareId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($id, $shareId): array {
			$this->rateLimit->assertAllowed($userId, 'share_mutation', 10, 60);
			$this->shares->deleteShare($userId, $id, $shareId);
			return [];
		});
	}

	/** api#listSharedWithMe — GET /api/playlists/shared-with-me (recipient surface). */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function listSharedWithMePlaylists(): JSONResponse
	{
		return $this->safe(fn (string $userId): array => [
			'playlists' => $this->playlists->listSharedWithMe($userId),
		]);
	}

	/**
	 * api#searchSharees — GET /api/sharees/search?q=…
	 *
	 * Recipient picker for the share dialog. Uses the platform collaborator
	 * search (IN-05 contract) so sharee-enumeration policies apply; users and
	 * groups only — the share service validates existence again at write time.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function searchSharees(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'sharee_search', 60, 60);
			$q = trim((string)$this->request->getParam('q', ''));
			if (mb_strlen($q) < 2) {
				return ['results' => [], 'hasMore' => false];
			}
			$limit = min(max(1, (int)$this->request->getParam('limit', 25)), 50);
			$offset = max(0, (int)$this->request->getParam('offset', 0));

			[$result, $hasMore] = $this->collaboratorSearch->search(
				$q,
				[IShare::TYPE_USER, IShare::TYPE_GROUP],
				false,
				$limit,
				$offset,
			);

			return [
				'results' => $this->formatShareeResults(is_array($result) ? $result : []),
				'hasMore' => (bool)$hasMore,
			];
		});
	}

	/**
	 * Strict permission coercion: only int or digit-string input is accepted;
	 * anything else (array, bool, float, garbage) becomes -1 so the service
	 * rejects it as invalid rather than silently defaulting to read.
	 *
	 * @param array<string, mixed> $body
	 */
	private function sharePermissionFromBody(array $body, bool $defaultToRead = true): int
	{
		$raw = $body['permission'] ?? null;
		// Create: absent → least-privilege default. Update: absent → reject
		// (a partial PUT must not silently downgrade an edit grant to read).
		if ($raw === null) {
			return $defaultToRead ? PlaylistShareService::PERMISSION_READ : -1;
		}
		if (is_int($raw)) {
			return $raw;
		}
		if (is_string($raw) && preg_match('/^-?\d+$/', $raw) === 1) {
			return (int)$raw;
		}
		return -1;
	}

	/**
	 * @param array<string, mixed> $result ISearchResult::asArray() output
	 * @return list<array{shareType: string, shareWith: string, label: string, exact: bool}>
	 */
	private function formatShareeResults(array $result): array
	{
		$out = [];
		$seen = [];
		foreach ([true, false] as $exact) {
			$buckets = $exact ? (is_array($result['exact'] ?? null) ? $result['exact'] : []) : $result;
			foreach (['users' => 'user', 'groups' => 'group'] as $bucket => $shareType) {
				$entries = $buckets[$bucket] ?? [];
				if (!is_array($entries)) {
					continue;
				}
				foreach ($entries as $entry) {
					if (!is_array($entry)) {
						continue;
					}
					$shareWith = is_array($entry['value'] ?? null)
						? (string)($entry['value']['shareWith'] ?? '')
						: '';
					if ($shareWith === '' || isset($seen[$shareType . ':' . $shareWith])) {
						continue;
					}
					$seen[$shareType . ':' . $shareWith] = true;
					$out[] = [
						'shareType' => $shareType,
						'shareWith' => $shareWith,
						'label' => is_string($entry['label'] ?? null) ? (string)$entry['label'] : $shareWith,
						'exact' => $exact,
					];
				}
			}
		}
		return $out;
	}
}
