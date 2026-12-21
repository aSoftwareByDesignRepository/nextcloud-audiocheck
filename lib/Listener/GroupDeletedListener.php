<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Listener;

use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\PlaylistShareService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<Event> */
class GroupDeletedListener implements IEventListener
{
	public function __construct(
		private AccessControlService $access,
		private LoggerInterface $logger,
		// Optional + nullable: autowired once PlaylistShareService is
		// registered; null before that (pre-sharing installs).
		private ?PlaylistShareService $shares = null,
	) {
	}

	public function handle(Event $event): void
	{
		if (!$event instanceof GroupDeletedEvent) {
			return;
		}
		$gid = $event->getGroup()->getGID();
		// Each purge gets its own guard so a failure cannot skip the other
		// (the group is already gone; leftovers would be inert but orphaned).
		foreach ([
			'access' => fn () => $this->access->purgeGroup($gid),
			// IN-05-AC-4: no share row may reference the deleted group.
			'shares' => fn () => $this->shares?->purgeForGroup($gid),
		] as $name => $step) {
			try {
				$step();
			} catch (\Throwable $e) {
				$this->logger->error('AudioCheck group-deleted cleanup failed', ['step' => $name, 'exception' => $e]);
			}
		}
	}
}
