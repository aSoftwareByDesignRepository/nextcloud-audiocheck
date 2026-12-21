<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Controller;

use OCA\AudioCheck\Controller\ArchiveApiTrait;
use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\ArchiveService;
use OCA\AudioCheck\Service\LibraryService;
use OCA\AudioCheck\Service\RateLimitService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Standalone harness for ArchiveApiTrait: ApiController will `use` the trait,
 * so the endpoint methods must work against the controller collaborators
 * ($request, $archive, $rateLimit, safe(), getJsonBody()).
 */
final class ArchiveApiHarness
{
	use ArchiveApiTrait;

	/** @var array<string, mixed> */
	private array $jsonBody = [];

	public function __construct(
		private IRequest $request,
		private ArchiveService $archive,
		private RateLimitService $rateLimit,
		private AccessControlService $access,
	) {
	}

	public function setJsonBody(array $body): void
	{
		$this->jsonBody = $body;
	}

	/** Mirrors ApiController::safe() — the paths these endpoints can hit. */
	private function safe(callable $operation): JSONResponse
	{
		try {
			return new JSONResponse(array_merge(['ok' => true], $operation($this->access->currentUserId())));
		} catch (ValidationException $e) {
			return new JSONResponse([
				'ok' => false,
				'message' => $e->getMessage(),
				'error' => ['code' => 'invalid_input'],
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/** @return array<string, mixed> */
	private function getJsonBody(): array
	{
		return $this->jsonBody;
	}
}

/**
 * BE-02 endpoint contract: kind filter on the list, JSON-body coercion for
 * archive/restore, malformed-key 422, rate-limit bucket hits.
 */
final class ArchiveApiTraitTest extends TestCase
{
	private ArchiveApiHarness $harness;

	/** @var array<string, mixed> */
	private array $params = [];

	private ArchiveService&MockObject $archive;
	private RateLimitService&MockObject $rateLimit;

	/** @var list<string> */
	private array $rateLimitBuckets = [];

	protected function setUp(): void
	{
		$this->params = [];
		$this->rateLimitBuckets = [];

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			fn (string $key, $default = null) => array_key_exists($key, $this->params) ? $this->params[$key] : $default,
		);

		$this->archive = $this->createMock(ArchiveService::class);

		$this->rateLimit = $this->createMock(RateLimitService::class);
		$this->rateLimit->method('assertAllowed')->willReturnCallback(function (string $u, string $bucket): void {
			$this->rateLimitBuckets[] = $bucket;
		});

		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willReturn('alice');

		$this->harness = new ArchiveApiHarness($request, $this->archive, $this->rateLimit, $access);
	}

	public function testListArchivedPassesKindFilter(): void
	{
		$this->params = ['kind' => 'audiobook'];
		$this->archive->expects(self::once())->method('listArchived')->with('alice', 'audiobook')->willReturn([
			['collectionKey' => 'k', 'label' => 'B', 'kind' => 'audiobook', 'archivedAt' => 1],
		]);
		$response = $this->harness->listArchived();
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertCount(1, $data['archived']);
	}

	public function testListArchivedIgnoresUnknownKind(): void
	{
		$this->params = ['kind' => 'video'];
		$this->archive->expects(self::once())->method('listArchived')->with('alice', null)->willReturn([]);
		$this->harness->listArchived();
	}

	public function testListArchivedAcceptsMusicKind(): void
	{
		$this->params = ['kind' => LibraryService::KIND_MUSIC];
		$this->archive->expects(self::once())->method('listArchived')->with('alice', 'music')->willReturn([]);
		$this->harness->listArchived();
	}

	public function testArchiveCollectionReadsJsonBodyAndRateLimits(): void
	{
		$this->harness->setJsonBody(['collectionKey' => '  abckey  ', 'label' => 'Done', 'kind' => 'audiobook']);
		$this->archive->expects(self::once())->method('archive')
			->with('alice', 'abckey', 'Done')
			->willReturn(['archived' => ['collectionKey' => 'abckey', 'label' => 'Done', 'kind' => 'audiobook', 'archivedAt' => 1], 'alreadyExisted' => false]);
		$response = $this->harness->archiveCollection();
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(['archive'], $this->rateLimitBuckets);
	}

	public function testArchiveCollectionRejectsMissingKey(): void
	{
		$this->harness->setJsonBody(['label' => 'x']);
		// Missing key reaches the service as '' → the service rejects it as
		// malformed → uniform 422 invalid_input at the API boundary.
		$this->archive->expects(self::once())->method('archive')->with('alice', '', 'x')
			->willThrowException(new ValidationException('Invalid collection key.', 0, null, ['collectionKey' => 'invalid']));
		$response = $this->harness->archiveCollection();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$data = $response->getData();
		self::assertFalse($data['ok']);
		self::assertSame('invalid_input', $data['error']['code']);
	}

	public function testRestoreReadsJsonBodyAndRateLimits(): void
	{
		$this->harness->setJsonBody(['collectionKey' => 'k1']);
		$this->archive->expects(self::once())->method('restore')->with('alice', 'k1')->willReturn(true);
		$response = $this->harness->restoreArchived();
		$data = $response->getData();
		self::assertTrue($data['restored']);
		self::assertSame(['archive_restore'], $this->rateLimitBuckets);
	}

	public function testNonStringCollectionKeyIsCoercedToEmpty(): void
	{
		$this->harness->setJsonBody(['collectionKey' => ['nested' => 1]]);
		$this->archive->expects(self::once())->method('archive')->with('alice', '', null)->willReturn(['archived' => [], 'alreadyExisted' => false]);
		$this->harness->archiveCollection();
	}
}
