<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\BackgroundJob;

use OCA\AudioCheck\BackgroundJob\ContinuityRetentionJob;
use OCA\AudioCheck\Service\ContinuityService;
use OCA\AudioCheck\Service\UpgradeBackupService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * IN-01 retention: the daily job purges under the shared upgrade-backup
 * lock and skips cleanly while a restore holds it.
 */
final class ContinuityRetentionJobTest extends TestCase
{
	private function invokeRun(ContinuityRetentionJob $job): void
	{
		$m = new \ReflectionMethod($job, 'run');
		$m->invoke($job, null);
	}

	public function testRunPurgesExpiredTombstones(): void
	{
		$continuity = $this->createMock(ContinuityService::class);
		$continuity->expects($this->once())->method('purgeExpiredTombstones')
			->willReturn(['playlists' => 2, 'bookmarks' => 1, 'orphanedItems' => 0]);

		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())->method('acquireLock')
			->with(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED);
		$locking->expects($this->once())->method('releaseLock')
			->with(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info');

		$this->invokeRun(new ContinuityRetentionJob(
			$this->createMock(ITimeFactory::class),
			$continuity,
			$locking,
			$logger,
		));
	}

	public function testLockContentionSkipsWithoutPurging(): void
	{
		$continuity = $this->createMock(ContinuityService::class);
		$continuity->expects($this->never())->method('purgeExpiredTombstones');

		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')->willThrowException(new LockedException('restore running'));
		$locking->expects($this->never())->method('releaseLock');

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$this->invokeRun(new ContinuityRetentionJob(
			$this->createMock(ITimeFactory::class),
			$continuity,
			$locking,
			$logger,
		));
	}

	public function testPurgeFailureIsLoggedAndLockReleased(): void
	{
		$continuity = $this->createMock(ContinuityService::class);
		$continuity->method('purgeExpiredTombstones')->willThrowException(new \RuntimeException('db gone'));

		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())->method('releaseLock');

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		$this->invokeRun(new ContinuityRetentionJob(
			$this->createMock(ITimeFactory::class),
			$continuity,
			$locking,
			$logger,
		));
	}
}
