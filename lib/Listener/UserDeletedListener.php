<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Listener;

use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\ArchiveService;
use OCA\AudioCheck\Service\BookmarkService;
use OCA\AudioCheck\Service\PlaylistShareService;
use OCA\AudioCheck\Service\PlayQueueService;
use OCA\AudioCheck\Service\ScanService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<Event> */
class UserDeletedListener implements IEventListener
{
	public function __construct(
		private AccessControlService $access,
		private ScanService $scan,
		private PlayQueueService $queue,
		private LoggerInterface $logger,
		// Optional + nullable: the container autowires it once the service is
		// registered; before that it resolves to null and purge is skipped.
		private ?PlaylistShareService $shares = null,
		// IN-01 continuity purge. The service is built by a parallel crew; a
		// nullable typed param resolves to null via the DI default fallback
		// while OCA\AudioCheck\Service\ContinuityService does not exist yet,
		// and autowires to the real service once it lands.
		// Contract: ContinuityService::purgeUser(string $userId): void.
		private ?\OCA\AudioCheck\Service\ContinuityService $continuity = null,
		private ?BookmarkService $bookmarks = null,
		private ?ArchiveService $archive = null,
	) {
	}

	public function handle(Event $event): void
	{
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		// Every purge runs in its OWN guard: the user is already gone, so a
		// failure in one cleanup must neither break the deletion event chain
		// nor skip the remaining purges (leftover rows would otherwise linger
		// forever — see the archive/track orphan bug).
		$steps = [
			'access' => fn () => $this->access->purgeUser($uid),
			// Share rows must go BEFORE playlist rows disappear in purgeUserData
			// (recipient + grantor + owned-playlist shares).
			'shares' => fn () => $this->shares?->purgeForUser($uid),
			'continuity' => function () use ($uid): void {
				if ($this->continuity !== null && method_exists($this->continuity, 'purgeUser')) {
					$this->continuity->purgeUser($uid);
				}
			},
			'bookmarks' => fn () => $this->bookmarks?->purgeUser($uid),
			'archive' => fn () => $this->archive?->purgeUser($uid),
			'scan' => fn () => $this->scan->purgeUserData($uid),
			'queue' => fn () => $this->queue->purgeUser($uid),
		];
		foreach ($steps as $name => $step) {
			try {
				$step();
			} catch (\Throwable $e) {
				$this->logger->error('AudioCheck user-deleted cleanup failed', ['step' => $name, 'exception' => $e]);
			}
		}
	}
}
