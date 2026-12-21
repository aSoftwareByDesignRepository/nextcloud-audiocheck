<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Controller;

use OCA\AudioCheck\Service\ArchiveService;
use OCA\AudioCheck\Service\LibraryService;
use OCA\AudioCheck\Util\CollectionIdentity;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;

/**
 * BE-02 / UX-02 archive endpoints, `use`d by ApiController so the routes stay
 * on `api#…`.
 *
 * Collaborators supplied by the using controller (not redeclared here):
 * `private ArchiveService $archive`, `private RateLimitService $rateLimit`,
 * `private IRequest $request` (from Controller), and the private `safe()` /
 * `getJsonBody()` helpers.
 *
 * Kind/label in the POST body are advisory at best — the decoded collection
 * key is authoritative for kind (decision 20261220: components are never
 * accepted from clients).
 */
trait ArchiveApiTrait
{
	/**
	 * api#listArchived — GET /api/archived?kind=audiobook
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function listArchived(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$kind = $this->request->getParam('kind');
			$kind = is_string($kind) && in_array($kind, [LibraryService::KIND_MUSIC, LibraryService::KIND_AUDIOBOOK], true)
				? $kind
				: null;
			return ['archived' => $this->archive->listArchived($userId, $kind)];
		});
	}

	/**
	 * api#archiveCollection — POST /api/archived {collectionKey, label?, kind?}
	 * Idempotent create; `kind` in the body is ignored on purpose.
	 */
	#[NoAdminRequired]
	public function archiveCollection(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'archive', 60, 60);
			$body = $this->getJsonBody();
			$collectionKey = isset($body['collectionKey']) && is_string($body['collectionKey'])
				? trim($body['collectionKey'])
				: '';
			$label = isset($body['label']) && is_string($body['label']) ? $body['label'] : null;
			return $this->archive->archive($userId, $collectionKey, $label);
		});
	}

	/**
	 * api#restoreArchived — POST /api/archived/restore {collectionKey}
	 * Idempotent delete; reports whether a row existed.
	 */
	#[NoAdminRequired]
	public function restoreArchived(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->rateLimit->assertAllowed($userId, 'archive_restore', 60, 60);
			$body = $this->getJsonBody();
			$collectionKey = isset($body['collectionKey']) && is_string($body['collectionKey'])
				? trim($body['collectionKey'])
				: '';
			return ['restored' => $this->archive->restore($userId, $collectionKey)];
		});
	}

	/**
	 * `archived` listing param shared by the tracks/ids/collections/facets
	 * endpoints; validation lives in CollectionIdentity (invalid → 422).
	 */
	protected function archivedFilterParam(): string
	{
		return CollectionIdentity::normalizeArchivedFilter($this->request->getParam('archived'));
	}
}
