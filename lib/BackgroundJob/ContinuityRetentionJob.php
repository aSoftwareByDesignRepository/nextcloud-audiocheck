<?php

declare(strict_types=1);

namespace OCA\AudioCheck\BackgroundJob;

use OCA\AudioCheck\Service\ContinuityService;
use OCA\AudioCheck\Service\UpgradeBackupService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Continuity retention (SPEC IN-01): tombstoned playlists/bookmarks are
 * purged 90 days after their stamp so "deleted" eventually stops occupying
 * rows, and orphaned playlist items are reclaimed. Runs daily; counts only
 * are logged — never names, notes or fingerprints (TH-12).
 */
class ContinuityRetentionJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private ContinuityService $continuity,
		private ILockingProvider $locking,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
	}

	protected function run($argument): void
	{
		// Shared lock on the upgrade-backup key (same pattern as
		// ScanSchedulerJob): a restore holds it exclusively and the purge
		// must not interleave with a mid-restore wipe+reinsert.
		try {
			$this->locking->acquireLock(
				UpgradeBackupService::LOCK_KEY,
				ILockingProvider::LOCK_SHARED,
				'continuity retention',
			);
		} catch (LockedException) {
			$this->logger->warning(
				'AudioCheck: skipping continuity retention — upgrade backup/restore in progress.',
				['app' => 'audiocheck'],
			);
			return;
		}
		try {
			$purged = $this->continuity->purgeExpiredTombstones();
			if ($purged['playlists'] > 0 || $purged['bookmarks'] > 0 || $purged['orphanedItems'] > 0) {
				$this->logger->info('AudioCheck: continuity retention purged {playlists} playlist tombstones, {bookmarks} bookmark tombstones, {orphans} orphaned items', [
					'app' => 'audiocheck',
					'playlists' => $purged['playlists'],
					'bookmarks' => $purged['bookmarks'],
					'orphans' => $purged['orphanedItems'],
				]);
			}
		} catch (\Throwable $e) {
			$this->logger->error('AudioCheck: continuity retention failed', ['app' => 'audiocheck', 'exception' => $e]);
		} finally {
			$this->locking->releaseLock(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED);
		}
	}
}
