<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Listener;

use OCA\AudioCheck\Listener\GroupDeletedListener;
use OCA\AudioCheck\Listener\UserDeletedListener;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\PlaylistShareService;
use OCA\AudioCheck\Service\PlayQueueService;
use OCA\AudioCheck\Service\ScanService;
use OCP\EventDispatcher\Event;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IGroup;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * IN-05-AC-4 / BE-07: share rows are purged on user/group deletion;
 * continuity purge is invoked only when the parallel crew's service is wired.
 */
final class SharePurgeListenerTest extends TestCase
{
	public function testUserDeletedPurgesShareRows(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->expects($this->once())->method('purgeUser')->with('gone');
		$scan = $this->createMock(ScanService::class);
		$scan->expects($this->once())->method('purgeUserData')->with('gone');
		$queue = $this->createMock(PlayQueueService::class);
		$shares = $this->createMock(PlaylistShareService::class);
		$shares->expects($this->once())->method('purgeForUser')->with('gone');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('gone');

		$listener = new UserDeletedListener($access, $scan, $queue, $this->createMock(LoggerInterface::class), $shares);
		$listener->handle(new UserDeletedEvent($user));
	}

	public function testUserDeletedWithoutShareServiceStillPurgesRest(): void
	{
		// Pre-sharing install shape: shares optional param stays null.
		$access = $this->createMock(AccessControlService::class);
		$access->expects($this->once())->method('purgeUser')->with('gone');
		$scan = $this->createMock(ScanService::class);
		$scan->expects($this->once())->method('purgeUserData')->with('gone');
		$queue = $this->createMock(PlayQueueService::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('gone');

		$listener = new UserDeletedListener($access, $scan, $queue, $this->createMock(LoggerInterface::class));
		$listener->handle(new UserDeletedEvent($user));
		$this->addToAssertionCount(1);
	}

	public function testFailingPurgeDoesNotSkipRemainingPurges(): void
	{
		// Regression: a single monolithic guard meant one throwing purge
		// (e.g. access cleanup on a half-deleted user) skipped every later
		// step — orphaned share/track/archive rows accumulated.
		$access = $this->createMock(AccessControlService::class);
		$access->method('purgeUser')->willThrowException(new \RuntimeException('boom'));
		$scan = $this->createMock(ScanService::class);
		$scan->expects($this->once())->method('purgeUserData')->with('gone');
		$queue = $this->createMock(PlayQueueService::class);
		$queue->expects($this->once())->method('purgeUser')->with('gone');
		$shares = $this->createMock(PlaylistShareService::class);
		$shares->expects($this->once())->method('purgeForUser')->with('gone');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('gone');

		$listener = new UserDeletedListener($access, $scan, $queue, $this->createMock(LoggerInterface::class), $shares);
		$listener->handle(new UserDeletedEvent($user));
	}

	public function testGroupDeletedPurgesGroupShares(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->expects($this->once())->method('purgeGroup')->with('team');
		$shares = $this->createMock(PlaylistShareService::class);
		$shares->expects($this->once())->method('purgeForGroup')->with('team');

		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('team');

		$listener = new GroupDeletedListener($access, $this->createMock(LoggerInterface::class), $shares);
		$listener->handle(new GroupDeletedEvent($group));
	}

	public function testGroupDeletedWithoutShareServiceIsHarmless(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->expects($this->once())->method('purgeGroup')->with('team');

		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('team');

		$listener = new GroupDeletedListener($access, $this->createMock(LoggerInterface::class));
		$listener->handle(new GroupDeletedEvent($group));
		$this->addToAssertionCount(1);
	}

	public function testGroupDeletedIgnoresForeignEvents(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->expects($this->never())->method('purgeGroup');
		$listener = new GroupDeletedListener($access, $this->createMock(LoggerInterface::class));
		$listener->handle(new Event());
	}
}
