<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Activity;

use OCA\AudioCheck\AppInfo\Application;
use OCA\AudioCheck\Service\ShareNotificationService;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;

/**
 * Parses the `playlist_shared` activity entry (IN-04 / BE-06).
 * Unknown subjects are rejected so the activity app can drop them.
 */
class Provider implements IProvider
{
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
	) {
	}

	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent
	{
		if ($event->getApp() !== Application::APP_ID) {
			throw new UnknownActivityException();
		}
		if ($event->getSubject() !== ShareNotificationService::SUBJECT_PLAYLIST_SHARED) {
			throw new UnknownActivityException();
		}

		$params = $event->getSubjectParameters();
		$name = is_string($params['playlist'] ?? null) ? (string)$params['playlist'] : '';
		$owner = is_string($params['owner'] ?? null) ? (string)$params['owner'] : $event->getAuthor();
		$playlistId = $event->getObjectId();
		if ($name === '' || $owner === '' || $playlistId <= 0) {
			throw new UnknownActivityException();
		}

		$l = $this->l10nFactory->get(Application::APP_ID, is_string($language) ? $language : null);
		$ownerName = $this->userManager->getDisplayName($owner) ?? $owner;
		$event->setParsedSubject($l->t('Playlist "%1$s" was shared with you by %2$s.', [$name, $ownerName]));
		$event->setLink($this->urlGenerator->linkToRouteAbsolute('audiocheck.page.playlist', ['id' => $playlistId]));
		$event->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')));

		return $event;
	}
}
