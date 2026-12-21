<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\ShareNotificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * IN-04 / BE-06: notification fan-out contract.
 *  - share → one notification + one activity entry per recipient
 *  - 24 h dedupe per (recipient, playlist)
 *  - group fan-out capped at 200 notifications, activity for everyone
 *  - scan failure → ≤1 notification per 6 h per user, no activity
 *  - deleted/no-access recipients are skipped; failures never escape
 */
final class ShareNotificationServiceTest extends TestCase
{
	private int $now = 1_700_000_000;
	/** @var array<string, string> */
	private array $userValues = [];

	/** @var \OCP\Notification\IManager&MockObject */
	private \OCP\Notification\IManager $notifications;
	/** @var \OCP\Activity\IManager&MockObject */
	private \OCP\Activity\IManager $activity;
	/** @var IUserManager&MockObject */
	private IUserManager $users;
	/** @var IGroupManager&MockObject */
	private IGroupManager $groups;
	/** @var AccessControlService&MockObject */
	private AccessControlService $access;
	/** @var LoggerInterface&MockObject */
	private LoggerInterface $logger;

	private ShareNotificationService $service;

	protected function setUp(): void
	{
		parent::setUp();
		$this->userValues = [];

		$this->notifications = $this->createMock(\OCP\Notification\IManager::class);
		$this->activity = $this->createMock(\OCP\Activity\IManager::class);
		$this->users = $this->createMock(IUserManager::class);
		$this->groups = $this->createMock(IGroupManager::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			fn (string $uid, string $app, string $key, string $default = ''): string =>
				$this->userValues[$uid . '|' . $key] ?? $default,
		);
		$config->method('setUserValue')->willReturnCallback(
			function (string $uid, string $app, string $key, string $value): void {
				$this->userValues[$uid . '|' . $key] = $value;
			},
		);

		$this->service = new ShareNotificationService(
			$this->notifications,
			$this->activity,
			$this->users,
			$this->groups,
			$config,
			$time,
			$this->access,
			$this->logger,
		);
	}

	private function allowUser(string $uid): void
	{
		$this->users->method('userExists')->willReturnCallback(
			static fn (string $u): bool => $u !== 'ghost',
		);
		$this->access->method('canUseApp')->willReturnCallback(
			static fn (string $u): bool => $u !== 'noaccess',
		);
	}

	private function notification(): \OCP\Notification\INotification&MockObject
	{
		$n = $this->createMock(\OCP\Notification\INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setObject', 'setSubject', 'setLink', 'setMessage'] as $m) {
			$n->method($m)->willReturnSelf();
		}
		return $n;
	}

	private function event(): \OCP\Activity\IEvent&MockObject
	{
		$e = $this->createMock(\OCP\Activity\IEvent::class);
		foreach (['setApp', 'setType', 'setAffectedUser', 'setAuthor', 'setTimestamp', 'setObject', 'setSubject', 'setLink', 'setIcon'] as $m) {
			$e->method($m)->willReturnSelf();
		}
		return $e;
	}

	public function testShareSendsOneNotificationAndOneActivity(): void
	{
		$this->allowUser('bob');

		$notification = $this->notification();
		$notification->expects($this->once())->method('setSubject')
			->with('playlist_shared', ['playlist' => 'Road trip', 'owner' => 'alice', 'permission' => 2]);
		$notification->expects($this->once())->method('setObject')->with('playlist', '7');
		$notification->expects($this->once())->method('setUser')->with('bob');
		$this->notifications->method('createNotification')->willReturn($notification);
		$this->notifications->expects($this->once())->method('notify')->with($notification);

		$event = $this->event();
		$event->expects($this->once())->method('setSubject')
			->with('playlist_shared', ['playlist' => 'Road trip', 'owner' => 'alice', 'permission' => 2]);
		$event->expects($this->once())->method('setObject')->with('playlist', 7, 'Road trip');
		$event->expects($this->once())->method('setAffectedUser')->with('bob');
		$event->expects($this->once())->method('setAuthor')->with('alice');
		$this->activity->method('generateEvent')->willReturn($event);
		$this->activity->expects($this->once())->method('publish')->with($event);

		$this->service->notifyPlaylistSharedWithUser('bob', 7, 'Road trip', 'alice', 2);
	}

	public function testShareDedupeSuppressesNotificationWithin24h(): void
	{
		$this->allowUser('bob');
		$this->notifications->method('createNotification')->willReturnCallback(fn () => $this->notification());
		$this->activity->method('generateEvent')->willReturnCallback(fn () => $this->event());

		$this->notifications->expects($this->exactly(2))->method('notify');
		$this->activity->expects($this->exactly(3))->method('publish');

		// First share → notification #1.
		$this->service->notifyPlaylistSharedWithUser('bob', 7, 'P', 'alice', 1);
		// Re-share 1 h later → deduped notification, activity still logged.
		$this->now += 3600;
		$this->service->notifyPlaylistSharedWithUser('bob', 7, 'P', 'alice', 1);
		// After 24 h → notification #2.
		$this->now += ShareNotificationService::SHARE_NOTIFY_DEDUPE_SECONDS + 1;
		$this->service->notifyPlaylistSharedWithUser('bob', 7, 'P', 'alice', 1);
	}

	public function testOwnerAndUnknownAndNoAccessRecipientsAreSkipped(): void
	{
		$this->allowUser('bob');
		$this->notifications->expects($this->never())->method('notify');
		$this->activity->expects($this->never())->method('publish');

		$this->service->notifyPlaylistSharedWithUser('alice', 7, 'P', 'alice', 1); // owner
		$this->service->notifyPlaylistSharedWithUser('ghost', 7, 'P', 'alice', 1); // deleted
		$this->service->notifyPlaylistSharedWithUser('noaccess', 7, 'P', 'alice', 1); // no app access
	}

	public function testGroupFanOutCapsNotificationsAt200ButActivitiesForAll(): void
	{
		$this->allowUser('any');
		$members = [];
		for ($i = 0; $i < 210; $i++) {
			$u = $this->createMock(IUser::class);
			$u->method('getUID')->willReturn('member' . $i);
			$members[] = $u;
		}
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$members[] = $owner; // owner in own group — must be skipped
		$members[] = (function () {
			$u = $this->createMock(IUser::class);
			$u->method('getUID')->willReturn('noaccess');
			return $u;
		})();

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($members);
		$this->groups->method('get')->with('team')->willReturn($group);

		$this->notifications->method('createNotification')->willReturnCallback(fn () => $this->notification());
		$this->activity->method('generateEvent')->willReturnCallback(fn () => $this->event());

		// 211 candidates: minus owner, minus noaccess → 210 fan-out targets.
		$this->notifications->expects($this->exactly(200))->method('notify');
		$this->activity->expects($this->exactly(210))->method('publish');

		$this->service->notifyPlaylistSharedWithGroup('team', 7, 'P', 'alice', 2);
	}

	public function testScanFailureNotifiesOncePerSixHoursPerUser(): void
	{
		$this->allowUser('alice');

		$notification = $this->notification();
		$notification->expects($this->exactly(2))->method('setSubject')
			->with('scan_failed', ['library' => '/Music']);
		$this->notifications->method('createNotification')->willReturn($notification);
		$this->notifications->expects($this->exactly(2))->method('notify');
		$this->activity->expects($this->never())->method('publish'); // scans → no activity

		$this->service->notifyScanFailed('alice', '/Music');
		// 1 h later: suppressed.
		$this->now += 3600;
		$this->service->notifyScanFailed('alice', '/Music');
		// >6 h later: notified again.
		$this->now += ShareNotificationService::SCAN_NOTIFY_WINDOW_SECONDS;
		$this->service->notifyScanFailed('alice', '/Music');
	}

	public function testScanFailureDedupeIsPerUser(): void
	{
		$this->allowUser('any');
		$this->notifications->method('createNotification')->willReturnCallback(fn () => $this->notification());
		$this->notifications->expects($this->exactly(2))->method('notify');

		$this->service->notifyScanFailed('alice', '/Music');
		$this->service->notifyScanFailed('bob', '/Audio'); // different user → not deduped
	}

	public function testMissingGroupIsSilent(): void
	{
		$this->groups->method('get')->with('gone')->willReturn(null);
		$this->notifications->expects($this->never())->method('notify');
		$this->activity->expects($this->never())->method('publish');

		$this->service->notifyPlaylistSharedWithGroup('gone', 7, 'P', 'alice', 1);
	}

	public function testEmissionFailuresAreLoggedNeverThrown(): void
	{
		$this->allowUser('bob');
		$this->notifications->method('createNotification')
			->willThrowException(new \RuntimeException('notification backend down'));
		$this->activity->method('generateEvent')
			->willThrowException(new \RuntimeException('activity backend down'));
		$this->logger->expects($this->atLeastOnce())->method('error');

		// Must not throw — notification problems must not break scans/shares.
		$this->service->notifyPlaylistSharedWithUser('bob', 7, 'P', 'alice', 1);
		$this->service->notifyScanFailed('bob', '/Music');
		$this->addToAssertionCount(1);
	}
}
