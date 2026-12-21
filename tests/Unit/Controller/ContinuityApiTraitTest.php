<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Controller {
	// Same php://input shim as ApiControllerInvokeCoverageTest — guarded so
	// both files can coexist in one PHPUnit process.
	if (!function_exists(__NAMESPACE__ . '\\file_get_contents')) {
		function file_get_contents(string $filename, bool $use_include_path = false, $context = null, int $offset = 0, ?int $length = null): string|false
		{
			if ($filename === 'php://input') {
				return $GLOBALS['__AC_API_JSON_BODY'] ?? '';
			}
			if ($length === null) {
				return \file_get_contents($filename, $use_include_path, $context, $offset);
			}
			return \file_get_contents($filename, $use_include_path, $context, $offset, $length);
		}
	}
}

namespace OCA\AudioCheck\Tests\Unit\Controller {

use OCA\AudioCheck\Controller\ContinuityApiTrait;
use OCA\AudioCheck\Exception\AccessDeniedException;
use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\ContinuityService;
use OCA\AudioCheck\Service\RateLimitService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Test harness: hosts the trait exactly the way ApiController does — same
 * private `safe`/`ok`/`error` envelope (mirrored verbatim; after wiring,
 * ApiControllerInvokeCoverageTest exercises the real host).
 */
final class ContinuityHarness extends Controller
{
	use ContinuityApiTrait;

	public function __construct(
		string $appName,
		IRequest $request,
		private AccessControlService $access,
		private ContinuityService $continuity,
		private RateLimitService $rateLimit,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	// ── Mirrored from ApiController (do not diverge) ────────────────────

	/** @param callable(string): array<string, mixed> $operation */
	private function safe(callable $operation): JSONResponse
	{
		try {
			$userId = $this->access->currentUserId();
			return $this->ok($operation($userId));
		} catch (ValidationException $e) {
			$fields = $e->getFields();
			return $this->error($this->l10n->t($e->getMessage()), Http::STATUS_UNPROCESSABLE_ENTITY, 'invalid_input', $fields !== null ? ['fields' => $fields] : []);
		} catch (\InvalidArgumentException $e) {
			return $this->error($e->getMessage(), Http::STATUS_BAD_REQUEST, 'invalid_input');
		} catch (AccessDeniedException) {
			return $this->error('access_denied', Http::STATUS_FORBIDDEN, 'access_denied');
		} catch (NotFoundException) {
			return $this->error('not_found', Http::STATUS_NOT_FOUND, 'not_found');
		} catch (\Throwable $e) {
			$this->logger->error('AudioCheck API unexpected error', ['exception' => $e]);
			return $this->error('internal_error', Http::STATUS_INTERNAL_SERVER_ERROR, 'internal_error');
		}
	}

	/** @param array<string, mixed> $data */
	private function ok(array $data): JSONResponse
	{
		return new JSONResponse(array_merge(['ok' => true], $data));
	}

	/** @param array<string, mixed> $extra */
	private function error(string $message, int $status, string $code, array $extra = []): JSONResponse
	{
		return new JSONResponse(array_merge([
			'ok' => false,
			'message' => $message,
			'error' => ['code' => $code],
		], $extra), $status);
	}
}

/**
 * IN-01 / BE-08 endpoint contract: route-shaped methods, rate limiting,
 * bounded bodies, and the uniform error envelope.
 */
final class ContinuityApiTraitTest extends TestCase
{
	/** @var ContinuityService&MockObject */
	private ContinuityService $continuity;
	/** @var RateLimitService&MockObject */
	private RateLimitService $rateLimit;
	private ContinuityHarness $controller;
	/** @var array<string, string> */
	private array $headers = [];

	protected function setUp(): void
	{
		parent::setUp();
		$GLOBALS['__AC_API_JSON_BODY'] = '';
		$this->headers = [];

		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(
			fn (string $name): string => $this->headers[strtolower($name)] ?? '',
		);

		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willReturn('alice');

		$this->continuity = $this->createMock(ContinuityService::class);
		$this->rateLimit = $this->createMock(RateLimitService::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $m): string => 'l10n:' . $m);

		$this->controller = new ContinuityHarness(
			'audiocheck',
			$request,
			$access,
			$this->continuity,
			$this->rateLimit,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['__AC_API_JSON_BODY']);
		parent::tearDown();
	}

	private function setJsonBody(array|string $body): void
	{
		$GLOBALS['__AC_API_JSON_BODY'] = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);
	}

	public function testGetContinuityReturnsSnapshotAndIsRateLimited(): void
	{
		$this->rateLimit->expects($this->once())->method('assertAllowed')->with('alice', 'continuity', 30, 60);
		$this->continuity->expects($this->once())->method('getSnapshot')->with('alice')
			->willReturn(['enabled' => true, 'serverTime' => 5, 'progress' => [], 'playlists' => [], 'bookmarks' => []]);

		$response = $this->controller->getContinuity();
		$data = $response->getData();
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($data['ok']);
		self::assertTrue($data['enabled']);
		self::assertSame(5, $data['serverTime']);
	}

	public function testSyncProgressPassesDecodedBodyAndEchoesWinners(): void
	{
		$row = ['fingerprint' => str_repeat('ab', 32), 'positionMs' => 1, 'durationMs' => 2, 'playbackSpeed' => 100, 'finished' => false, 'updatedAt' => 10];
		$this->setJsonBody(['progress' => [$row]]);
		$this->continuity->expects($this->once())->method('syncProgress')
			->with('alice', ['progress' => [$row]])
			->willReturn([$row + ['serverUpdatedAt' => 9]]);

		$response = $this->controller->syncContinuityProgress();
		$data = $response->getData();
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(9, $data['progress'][0]['serverUpdatedAt']);
	}

	public function testOversizedBodyIsRejectedBeforeDecoding(): void
	{
		$this->headers['content-length'] = (string)(ContinuityService::MAX_REQUEST_BYTES + 1);
		$this->continuity->expects($this->never())->method('syncProgress');
		$this->rateLimit->expects($this->once())->method('assertAllowed');

		$response = $this->controller->syncContinuityProgress();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('invalid_input', $response->getData()['error']['code']);
	}

	public function testOversizedBodyWithoutContentLengthIsRejected(): void
	{
		$this->setJsonBody(str_repeat('x', ContinuityService::MAX_REQUEST_BYTES + 1));
		$this->continuity->expects($this->never())->method('syncPlaylists');
		$response = $this->controller->syncContinuityPlaylists();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
	}

	public function testInvalidJsonIsRejected(): void
	{
		$this->setJsonBody('{broken');
		$response = $this->controller->syncContinuityPlaylists();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('l10n:Invalid JSON body.', $response->getData()['message']);
	}

	public function testListBodyIsRejected(): void
	{
		$this->setJsonBody([1, 2, 3]);
		$response = $this->controller->syncContinuityBookmarks();
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertStringContainsString('JSON object', $response->getData()['message']);
	}

	public function testOptOutWriteMapsToForbidden(): void
	{
		$this->setJsonBody(['progress' => []]);
		$this->continuity->method('syncProgress')->willThrowException(new AccessDeniedException());
		$response = $this->controller->syncContinuityProgress();
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame('access_denied', $response->getData()['error']['code']);
	}

	public function testDeleteContinuityErasesEvenWhenOptedOut(): void
	{
		$this->continuity->expects($this->once())->method('deleteAll')->with('alice');
		$response = $this->controller->deleteContinuity();
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['ok']);
	}

	public function testDeleteContinuityPlaylistPassesUuid(): void
	{
		$this->continuity->expects($this->once())->method('deletePlaylist')->with('alice', 'lp_abc-123');
		$response = $this->controller->deleteContinuityPlaylist('lp_abc-123');
		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUnknownPlaylistDeleteMapsTo404(): void
	{
		$this->continuity->method('deletePlaylist')->willThrowException(new NotFoundException());
		$response = $this->controller->deleteContinuityPlaylist('lp_missing');
		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertSame('not_found', $response->getData()['error']['code']);
	}
}

}
