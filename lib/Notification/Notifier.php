<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Notification;

use OCA\AudioCheck\AppInfo\Application;
use OCA\AudioCheck\Service\ShareNotificationService;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Renders the two IN-04 notification subjects.
 *
 * Only known subjects are rendered. Unknown subjects and notifications whose
 * stored parameters no longer describe a live object are marked processed
 * instead of being shown with raw user input.
 */
class Notifier implements INotifier
{
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
	) {
	}

	public function getID(): string
	{
		return Application::APP_ID;
	}

	public function getName(): string
	{
		return 'AudioCheck';
	}

	public function prepare(INotification $notification, string $languageCode): INotification
	{
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		// A deleted recipient makes the notification unnecessary (IN-04-AC-5).
		$recipient = $notification->getUser();
		if ($recipient !== '' && !$this->userManager->userExists($recipient)) {
			throw new AlreadyProcessedException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$params = $notification->getSubjectParameters();

		switch ($notification->getSubject()) {
			case ShareNotificationService::SUBJECT_SCAN_FAILED:
				$library = $this->stringParam($params, 'library');
				if ($library === null) {
					throw new AlreadyProcessedException();
				}
				$notification->setParsedSubject($l->t('Scan of library "%s" failed.', [$library]))
					->setLink($this->urlGenerator->linkToRouteAbsolute('audiocheck.page.library'));
				return $notification;

			case ShareNotificationService::SUBJECT_PLAYLIST_SHARED:
				$name = $this->stringParam($params, 'playlist');
				$owner = $this->stringParam($params, 'owner');
				$playlistId = (int)$notification->getObjectId();
				if ($name === null
					|| $owner === null
					|| $notification->getObjectType() !== ShareNotificationService::OBJECT_PLAYLIST
					|| $playlistId <= 0) {
					throw new AlreadyProcessedException();
				}
				$ownerName = $this->userManager->getDisplayName($owner) ?? $owner;
				$notification->setParsedSubject($l->t('Playlist "%1$s" was shared with you by %2$s.', [$name, $ownerName]))
					->setLink($this->urlGenerator->linkToRouteAbsolute('audiocheck.page.playlist', ['id' => $playlistId]));
				return $notification;

			default:
				throw new AlreadyProcessedException();
		}
	}

	/** @param array<string, mixed> $params */
	private function stringParam(array $params, string $key): ?string
	{
		$value = $params[$key] ?? null;
		return is_string($value) && $value !== '' ? $value : null;
	}
}
