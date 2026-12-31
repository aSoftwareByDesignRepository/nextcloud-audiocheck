<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Middleware;

use OCA\AudioCheck\AppInfo\Application;
use OCA\AudioCheck\Exception\AppAccessDeniedException;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\InstanceBrandService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

class AppAccessMiddleware extends Middleware
{
	public function __construct(
		private IUserSession $userSession,
		private AccessControlService $accessControl,
		private IRequest $request,
		private IURLGenerator $urlGenerator,
		private IFactory $l10nFactory,
		private LoggerInterface $logger,
		private readonly ?InstanceBrandService $instanceBrand = null,
	) {
	}

	private function brandName(): string
	{
		return $this->instanceBrand?->name() ?? InstanceBrandService::FALLBACK_NAME;
	}

	public function beforeController($controller, $methodName): void
	{
		$class = is_object($controller) ? get_class($controller) : '';
		if (!str_starts_with($class, 'OCA\\AudioCheck\\Controller\\')) {
			return;
		}

		$user = $this->userSession->getUser();
		if ($user === null) {
			return;
		}
		$uid = $user->getUID();
		if ($this->accessControl->canUseApp($uid)) {
			return;
		}

		$reason = $this->accessControl->denialReasonWhenCannotUseApp($uid);
		$this->logger->warning('audiocheck app access denied', [
			'userId' => $uid,
			'path' => $this->request->getPathInfo(),
			'reason' => $reason,
		]);
		throw new AppAccessDeniedException('app_access_denied', 0, null, $reason);
	}

	public function afterException($controller, $methodName, \Exception $exception)
	{
		if (!$exception instanceof AppAccessDeniedException) {
			throw $exception;
		}

		$path = (string)($this->request->getPathInfo() ?? '');
		$isApi = str_contains($path, '/api/') || $this->request->getMethod() !== 'GET';
		$accept = strtolower((string)$this->request->getHeader('Accept'));
		$contentType = strtolower((string)$this->request->getHeader('Content-Type'));
		$xRequestedWith = strtolower((string)$this->request->getHeader('X-Requested-With'));
		$wantsJson = str_contains($accept, 'application/json')
			|| str_contains($contentType, 'application/json')
			|| $xRequestedWith === 'xmlhttprequest';

		if ($isApi || $wantsJson) {
			return new JSONResponse([
				'ok' => false,
				'error' => ['code' => 'access_denied'],
				'message' => 'access_denied',
			], Http::STATUS_FORBIDDEN);
		}

		$l = $this->l10nFactory->get(Application::APP_ID);
		$message = $l->t('You do not have access to AudioCheck. Your account is not among the users or groups allowed to use this app. Ask a server or app administrator if you need access.');
		$response = new TemplateResponse(Application::APP_ID, 'access-denied', [
			'message' => $message,
			'homeUrl' => $this->urlGenerator->linkToDefaultPageUrl(),
			'homeLabel' => $l->t('Back to %s', [$this->brandName()]),
			'instanceName' => $this->brandName(),
		]);
		$response->setStatus(Http::STATUS_FORBIDDEN);
		$response->renderAs(TemplateResponse::RENDER_AS_USER);
		return $response;
	}
}
