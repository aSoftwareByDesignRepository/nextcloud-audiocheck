<?php

declare(strict_types=1);

namespace OCA\AudioCheck\BackgroundJob;

use OCA\AudioCheck\Service\BookmarkService;
use OCA\AudioCheck\Service\UpgradeBackupService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * SPEC §34.5 A-05 — daily repair of ac_bookmarks identity violations.
 *
 * Rows with both or neither of file_id/fingerprint set are already skipped
 * on read (BookmarkService::rowToBookmark); this job reports and removes
 * them — never silently merges. Runs under the shared upgrade-backup lock
 * like every app-table mutator.
 */
class BookmarkIdentityRepairJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private BookmarkService $bookmarks,
		private ILockingProvider $locking,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
	}

	protected function run($argument): void
	{
		// Shared lock on the upgrade-backup key (see ScanSchedulerJob): a
		// restore wipes+reinserts app tables — repair must not interleave.
		try {
			$this->locking->acquireLock(
				UpgradeBackupService::LOCK_KEY,
				ILockingProvider::LOCK_SHARED,
				'bookmark identity repair',
			);
		} catch (LockedException) {
			$this->logger->warning(
				'AudioCheck: skipping bookmark identity repair — upgrade backup/restore in progress.',
				['app' => 'audiocheck'],
			);
			return;
		}
		try {
			$removed = $this->bookmarks->repairInvalidIdentities();
			if ($removed > 0) {
				$this->logger->info('AudioCheck: bookmark identity repair removed invalid rows', [
					'app' => 'audiocheck',
					'count' => $removed,
				]);
			}
		} catch (\Throwable $e) {
			$this->logger->error('AudioCheck: bookmark identity repair failed', [
				'app' => 'audiocheck',
				'exception' => $e,
			]);
		} finally {
			$this->locking->releaseLock(UpgradeBackupService::LOCK_KEY, ILockingProvider::LOCK_SHARED);
		}
	}
}
