<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Controller {

use OCA\AudioCheck\Controller\ShareApiTrait;
use OCA\AudioCheck\Exception\AccessDeniedException;
use OCA\AudioCheck\Exception\AudioCheckException;
use OCA\AudioCheck\Exception\ConflictException;
use OCA\AudioCheck\Exception\InternalErrorException;
use OCA\AudioCheck\Exception\NotAuthenticatedException;
use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Exception\RateLimitExceededException;
use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\PlaylistService;
use OCA\AudioCheck\Service\PlaylistShareService;
use OCA\AudioCheck\Service\RateLimitService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Test double: consumes the trait exactly like ApiController will. `safe` /
 * `ok` / `error` / `getJsonBody` mirror ApiController::safe()'s
 * exception→(status, body) mapping so the uniform-404 contract is asserted
 * against the real production error shape.
 *
 * @internal
 */
final class ShareApiStubController
{
	use ShareApiTrait;

	public function __construct(
		private IRequest $request,
		private AccessControlService $access,
		private RateLimitService $rateLimit,
		private PlaylistShareService $shares,
		private PlaylistService $playlists,
		private ISearch $collaboratorSearch,
		private LoggerInterface $logger,
		private IL10N $l10n,
	) {
	}

	/** @param callable(string): array<string, mixed> $operation */
	private function safe(callable $operation): JSONResponse
	{
		try {
			$userId = $this->access->currentUserId();
			return $this->ok($operation($userId));
		} catch (ValidationException $e) {
			$fields = $e->getFields();
			return $this->error($this->l10n->t($e->getMessage()), Http::STATUS_UNPROCESSABLE_ENTITY, 'invalid_input', $fields !== null ? ['fields' => $fields] : []);
		} catch (ConflictException $e) {
			return $this->error($e->getMessage(), Http::STATUS_CONFLICT, 'conflict');
		} catch (\InvalidArgumentException $e) {
			return $this->error($e->getMessage(), Http::STATUS_BAD_REQUEST, 'invalid_input');
		} catch (NotAuthenticatedException) {
			return $this->error('not_authenticated', Http::STATUS_UNAUTHORIZED, 'not_authenticated');
		} catch (AccessDeniedException) {
			return $this->error('access_denied', Http::STATUS_FORBIDDEN, 'access_denied');
		} catch (NotFoundException) {
			return $this->error('not_found', Http::STATUS_NOT_FOUND, 'not_found');
		} catch (RateLimitExceededException) {
			return $this->error('rate_limit_exceeded', Http::STATUS_TOO_MANY_REQUESTS, 'rate_limit_exceeded');
		} catch (InternalErrorException|AudioCheckException $e) {
			$this->logger->error('AudioCheck API error', ['exception' => $e]);
			return $this->error('internal_error', Http::STATUS_INTERNAL_SERVER_ERROR, 'internal_error');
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

	/** @return array<string, mixed> */
	private function getJsonBody(): array
	{
		return $GLOBALS['__AC_SHARE_JSON_BODY'] ?? [];
	}
}

/**
 * IN-05 / BE-07: route-level contract for the share endpoints.
 */
final class ShareApiTraitTest extends TestCase
{
	private ShareApiStubController $controller;

	/** @var PlaylistShareService&MockObject */
	private PlaylistShareService $shares;
	/** @var PlaylistService&MockObject */
	private PlaylistService $playlists;
	/** @var RateLimitService&MockObject */
	private RateLimitService $rateLimit;
	/** @var ISearch&MockObject */
	private ISearch $collaboratorSearch;
	/** @var IRequest&MockObject */
	private IRequest $request;

	protected function setUp(): void
	{
		parent::setUp();
		$GLOBALS['__AC_SHARE_JSON_BODY'] = [];

		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getParams')->willReturnCallback(fn (): array => $this->params);
		$this->request->method('getParam')->willReturnCallback(
			fn (string $key, $default = null) => array_key_exists($key, $this->params) ? $this->params[$key] : $default,
		);

		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willReturn('alice');

		$this->shares = $this->createMock(PlaylistShareService::class);
		$this->playlists = $this->createMock(PlaylistService::class);
		$this->rateLimit = $this->createMock(RateLimitService::class);
		$this->collaboratorSearch = $this->createMock(ISearch::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $m): string => $m);

		$this->controller = new ShareApiStubController(
			$this->request,
			$access,
			$this->rateLimit,
			$this->shares,
			$this->playlists,
			$this->collaboratorSearch,
			$this->createMock(LoggerInterface::class),
			$l10n,
		);
	}

	/** @var array<string, mixed> */
	private array $params = [];

	protected function tearDown(): void
	{
		unset($GLOBALS['__AC_SHARE_JSON_BODY']);
		parent::tearDown();
	}

	public function testListSharesHappyPath(): void
	{
		$this->params = ['page' => 2, 'limit' => 25];
		$this->shares->expects($this->once())->method('listShares')
			->with('alice', 7, 2, 25)
			->willReturn(['shares' => [], 'total' => 0, 'page' => 2, 'limit' => 25]);

		$response = $this->controller->listPlaylistShares(7);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['ok']);
	}

	public function testCreateShareAppliesRateLimitAndPassesPayload(): void
	{
		$GLOBALS['__AC_SHARE_JSON_BODY'] = ['shareType' => 'user', 'shareWith' => 'bob', 'permission' => 2];
		$this->rateLimit->expects($this->once())->method('assertAllowed')
			->with('alice', 'share_mutation', 10, 60);
		$this->shares->expects($this->once())->method('upsertShare')
			->with('alice', 7, 'user', 'bob', 2)
			->willReturn(['id' => 1]);

		$response = $this->controller->createPlaylistShare(7);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testCreateShareDefaultsPermissionToRead(): void
	{
		$GLOBALS['__AC_SHARE_JSON_BODY'] = ['shareType' => 'user', 'shareWith' => 'bob'];
		$this->shares->expects($this->once())->method('upsertShare')
			->with('alice', 7, 'user', 'bob', PlaylistShareService::PERMISSION_READ)
			->willReturn(['id' => 1]);
		$this->controller->createPlaylistShare(7);
	}

	public function testCreateShareRejectsForgedArrayPermission(): void
	{
		$GLOBALS['__AC_SHARE_JSON_BODY'] = ['shareType' => 'user', 'shareWith' => 'bob', 'permission' => ['evil']];
		$this->shares->expects($this->once())->method('upsertShare')
			->with('alice', 7, 'user', 'bob', -1)
			->willThrowException(new ValidationException('Choose a valid permission.', 0, null, ['permission' => 'Choose a valid permission.']));

		$response = $this->controller->createPlaylistShare(7);
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('invalid_input', $response->getData()['error']['code']);
		self::assertSame(['permission' => 'Choose a valid permission.'], $response->getData()['fields']);
	}

	public function testUpdateAndDeleteApplyRateLimit(): void
	{
		$GLOBALS['__AC_SHARE_JSON_BODY'] = ['permission' => 2];
		$this->rateLimit->expects($this->exactly(2))->method('assertAllowed')
			->with('alice', 'share_mutation', 10, 60);
		$this->shares->method('updateSharePermission')->willReturn(['id' => 3]);
		$this->shares->method('deleteShare')->willReturnCallback(static function (): void {});

		self::assertSame(Http::STATUS_OK, $this->controller->updatePlaylistShare(7, 3)->getStatus());
		self::assertSame(Http::STATUS_OK, $this->controller->deletePlaylistShare(7, 3)->getStatus());
	}

	public function testSharedWithMeDelegatesToPlaylistService(): void
	{
		$this->playlists->expects($this->once())->method('listSharedWithMe')
			->with('alice')
			->willReturn([['id' => 7, 'shared' => true]]);

		$data = $this->controller->listSharedWithMePlaylists()->getData();
		self::assertTrue($data['ok']);
		self::assertSame(7, $data['playlists'][0]['id']);
	}

	public function testSearchShareesMergesExactAndWideResultsDeduped(): void
	{
		$this->params = ['q' => 'bob'];
		$this->collaboratorSearch->expects($this->once())->method('search')
			->with('bob', [\OCP\Share\IShare::TYPE_USER, \OCP\Share\IShare::TYPE_GROUP], false, 25, 0)
			->willReturn([[
				'users' => [
					['label' => 'Bob', 'value' => ['shareWith' => 'bob']],
				],
				'groups' => [
					['label' => 'Team', 'value' => ['shareWith' => 'team']],
				],
				'exact' => [
					'users' => [
						['label' => 'Bob', 'value' => ['shareWith' => 'bob']],
						['label' => 'Bobby', 'value' => ['shareWith' => 'bobby']],
					],
				],
			], true]);

		$data = $this->controller->searchSharees()->getData();
		self::assertTrue($data['ok']);
		self::assertTrue($data['hasMore']);
		self::assertSame(
			[
				['shareType' => 'user', 'shareWith' => 'bob', 'label' => 'Bob', 'exact' => true],
				['shareType' => 'user', 'shareWith' => 'bobby', 'label' => 'Bobby', 'exact' => true],
				['shareType' => 'group', 'shareWith' => 'team', 'label' => 'Team', 'exact' => false],
			],
			$data['results'],
		);
	}

	public function testSearchShareesShortQueryShortCircuits(): void
	{
		$this->params = ['q' => 'b'];
		$this->collaboratorSearch->expects($this->never())->method('search');
		$data = $this->controller->searchSharees()->getData();
		self::assertSame([], $data['results']);
		self::assertFalse($data['hasMore']);
	}

	/**
	 * IN-05-AC-5 / NN-16 / TH-11: missing and forbidden playlists must produce
	 * the IDENTICAL response body across every share route.
	 */
	public function testUniform404BodyAcrossAllShareRoutes(): void
	{
		$bodies = [];
		foreach ([99999, 7] as $playlistId) {
			// 99999 → missing; 7 → owned by somebody else (service decides).
			$this->shares = $this->createMock(PlaylistShareService::class);
			$this->shares->method('listShares')->willThrowException(new NotFoundException());
			$this->shares->method('upsertShare')->willThrowException(new NotFoundException());
			$this->shares->method('updateSharePermission')->willThrowException(new NotFoundException());
			$this->shares->method('deleteShare')->willThrowException(new NotFoundException());
			$this->rebuildController();

			foreach (['listPlaylistShares', 'createPlaylistShare', 'updatePlaylistShare', 'deletePlaylistShare'] as $method) {
				$GLOBALS['__AC_SHARE_JSON_BODY'] = ['shareType' => 'user', 'shareWith' => 'bob', 'permission' => 1];
				$response = match ($method) {
					'listPlaylistShares' => $this->controller->listPlaylistShares($playlistId),
					'createPlaylistShare' => $this->controller->createPlaylistShare($playlistId),
					'updatePlaylistShare' => $this->controller->updatePlaylistShare($playlistId, 5),
					'deletePlaylistShare' => $this->controller->deletePlaylistShare($playlistId, 5),
				};
				$bodies[$playlistId . ':' . $method] = json_encode([
					'status' => $response->getStatus(),
					'data' => $response->getData(),
				]);
			}
		}
		self::assertSame(1, count(array_unique($bodies)), 'All share routes must return the identical 404 body: ' . print_r($bodies, true));
		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller->listPlaylistShares(99999)->getStatus());
	}

	public function testRecipientShareCreateIs404(): void
	{
		$this->shares->method('upsertShare')->willThrowException(new NotFoundException());
		$this->rebuildController();
		$GLOBALS['__AC_SHARE_JSON_BODY'] = ['shareType' => 'user', 'shareWith' => 'carol', 'permission' => 2];

		$response = $this->controller->createPlaylistShare(7);
		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertSame('not_found', $response->getData()['error']['code']);
	}

	/** Route contract: mutations require CSRF, reads opt out (IN-05-AC-7). */
	public function testCsrfAnnotations(): void
	{
		$read = ['listPlaylistShares', 'listSharedWithMePlaylists', 'searchSharees'];
		$mutations = ['createPlaylistShare', 'updatePlaylistShare', 'deletePlaylistShare'];

		foreach (array_merge($read, $mutations) as $method) {
			$ref = new \ReflectionMethod($this->controller, $method);
			$attrs = array_map(static fn (\ReflectionAttribute $a): string => $a->getName(), $ref->getAttributes());
			self::assertContains(NoAdminRequired::class, $attrs, $method . ' must be NoAdminRequired');
			if (in_array($method, $read, true)) {
				self::assertContains(NoCSRFRequired::class, $attrs, $method . ' (read) must be NoCSRFRequired');
			} else {
				self::assertNotContains(NoCSRFRequired::class, $attrs, $method . ' (mutation) must NOT be NoCSRFRequired');
			}
		}
	}

	private function rebuildController(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('currentUserId')->willReturn('alice');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $m): string => $m);
		$this->controller = new ShareApiStubController(
			$this->request,
			$access,
			$this->rateLimit,
			$this->shares,
			$this->playlists,
			$this->collaboratorSearch,
			$this->createMock(LoggerInterface::class),
			$l10n,
		);
	}
}

}
