<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Service;

use OCA\AudioCheck\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * IN-04 / BE-06: emits the two AudioCheck notifications plus the single
 * `playlist_shared` activity entry.
 *
 * Contract pinned by lib/Notification/Notifier.php + lib/Activity/Provider.php:
 *  - subject `scan_failed`      → params: {library}, object type `scan`
 *  - subject `playlist_shared`  → params: {playlist, owner, permission},
 *    object type `playlist`, object id = playlist id
 *
 * Anti-spam (TH-04):
 *  - share notification dedupe: one per (recipient, playlist) per 24 h
 *  - group share fan-out: notifications capped at 200 recipients; further
 *    members get the activity entry only
 *  - scan failure: one notification per user per 6 h
 *
 * Emission is best-effort: every failure is logged, never thrown — a broken
 * notification pipeline must not break scans or share writes.
 */
class ShareNotificationService
{
	public const SUBJECT_SCAN_FAILED = 'scan_failed';
	public const SUBJECT_PLAYLIST_SHARED = 'playlist_shared';
	public const OBJECT_PLAYLIST = 'playlist';
	public const OBJECT_SCAN = 'scan';

	/** Notifications per group share fan-out; the rest get activity only. */
	public const GROUP_NOTIFY_CAP = 200;

	/** One share notification per (recipient, playlist) within this window. */
	public const SHARE_NOTIFY_DEDUPE_SECONDS = 86400;

	/** One scan-failure notification per user within this window. */
	public const SCAN_NOTIFY_WINDOW_SECONDS = 21600;

	private const PREF_SCAN_NOTIFIED_AT = 'notif_scan_failed_at';
	private const PREF_SHARE_NOTIFIED_PREFIX = 'notif_share_at_';

	public function __construct(
		private \OCP\Notification\IManager $notificationManager,
		private \OCP\Activity\IManager $activityManager,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private IConfig $config,
		private ITimeFactory $timeFactory,
		private AccessControlService $access,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Share with a single user: one activity entry + one notification
	 * (dedupe-capped). Called by PlaylistShareService on share create/update.
	 */
	public function notifyPlaylistSharedWithUser(
		string $recipientUid,
		int $playlistId,
		string $playlistName,
		string $ownerUid,
		int $permission,
	): void {
		try {
			$this->fanOut([$recipientUid], $playlistId, $playlistName, $ownerUid, $permission);
		} catch (\Throwable $e) {
			$this->logger->error('AudioCheck share notification failed', ['exception' => $e]);
		}
	}

	/**
	 * Share with a group: fans out over CURRENT members (live membership).
	 * Notifications are capped at {@see GROUP_NOTIFY_CAP}; the remaining
	 * members receive the activity entry only. Members who cannot use the
	 * app are skipped entirely (IN-04 failure modes).
	 */
	public function notifyPlaylistSharedWithGroup(
		string $gid,
		int $playlistId,
		string $playlistName,
		string $ownerUid,
		int $permission,
	): void {
		try {
			$group = $this->groupManager->get($gid);
			if ($group === null) {
				return;
			}
			$uids = [];
			foreach ($group->getUsers() as $user) {
				$uids[] = $user->getUID();
			}
			$this->fanOut($uids, $playlistId, $playlistName, $ownerUid, $permission);
		} catch (\Throwable $e) {
			$this->logger->error('AudioCheck group share notification failed', ['exception' => $e]);
		}
	}

	/**
	 * Scan failure → one notification per user per {@see SCAN_NOTIFY_WINDOW_SECONDS}.
	 * Activity is deliberately NOT emitted for scans (IN-04 contract).
	 */
	public function notifyScanFailed(string $userId, string $libraryLabel): void
	{
		try {
			if ($userId === '' || !$this->userManager->userExists($userId)) {
				return;
			}
			if (!$this->access->canUseApp($userId)) {
				return;
			}
			$now = $this->timeFactory->getTime();
			$last = (int)$this->config->getUserValue($userId, Application::APP_ID, self::PREF_SCAN_NOTIFIED_AT, '0');
			if ($last > 0 && ($now - $last) < self::SCAN_NOTIFY_WINDOW_SECONDS) {
				return;
			}

			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($userId)
				->setDateTime(new \DateTime('@' . $now))
				->setObject(self::OBJECT_SCAN, $userId)
				->setSubject(self::SUBJECT_SCAN_FAILED, [
					'library' => $libraryLabel,
				]);
			$this->notificationManager->notify($notification);
			$this->config->setUserValue($userId, Application::APP_ID, self::PREF_SCAN_NOTIFIED_AT, (string)$now);
		} catch (\Throwable $e) {
			$this->logger->error('AudioCheck scan-failure notification failed', ['exception' => $e]);
		}
	}

	/**
	 * @param list<string> $uids
	 */
	private function fanOut(array $uids, int $playlistId, string $playlistName, string $ownerUid, int $permission): void
	{
		$notified = 0;
		foreach ($uids as $uid) {
			if (!is_string($uid) || $uid === '' || $uid === $ownerUid) {
				continue;
			}
			if (!$this->userManager->userExists($uid)) {
				continue;
			}
			if (!$this->access->canUseApp($uid)) {
				continue;
			}

			$this->emitActivity($uid, $playlistId, $playlistName, $ownerUid, $permission);

			if ($notified >= self::GROUP_NOTIFY_CAP) {
				continue;
			}
			if ($this->recentlyNotifiedShare($uid, $playlistId)) {
				continue;
			}
			if ($this->emitNotification($uid, $playlistId, $playlistName, $ownerUid, $permission)) {
				$notified++;
			}
		}
	}

	private function emitNotification(
		string $uid,
		int $playlistId,
		string $playlistName,
		string $ownerUid,
		int $permission,
	): bool {
		try {
			$now = $this->timeFactory->getTime();
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($uid)
				->setDateTime(new \DateTime('@' . $now))
				->setObject(self::OBJECT_PLAYLIST, (string)$playlistId)
				->setSubject(self::SUBJECT_PLAYLIST_SHARED, [
					'playlist' => $playlistName,
					'owner' => $ownerUid,
					'permission' => $permission,
				]);
			$this->notificationManager->notify($notification);
			$this->config->setUserValue(
				$uid,
				Application::APP_ID,
				self::PREF_SHARE_NOTIFIED_PREFIX . $playlistId,
				(string)$now,
			);
			return true;
		} catch (\Throwable $e) {
			$this->logger->error('AudioCheck share notification emission failed', ['exception' => $e]);
			return false;
		}
	}

	private function emitActivity(
		string $uid,
		int $playlistId,
		string $playlistName,
		string $ownerUid,
		int $permission,
	): void {
		try {
			$event = $this->activityManager->generateEvent();
			$event->setApp(Application::APP_ID)
				->setType(Application::APP_ID)
				->setAffectedUser($uid)
				->setAuthor($ownerUid)
				->setTimestamp($this->timeFactory->getTime())
				->setObject(self::OBJECT_PLAYLIST, $playlistId, $playlistName)
				->setSubject(self::SUBJECT_PLAYLIST_SHARED, [
					'playlist' => $playlistName,
					'owner' => $ownerUid,
					'permission' => $permission,
				]);
			$this->activityManager->publish($event);
		} catch (\Throwable $e) {
			$this->logger->error('AudioCheck share activity emission failed', ['exception' => $e]);
		}
	}

	private function recentlyNotifiedShare(string $uid, int $playlistId): bool
	{
		$last = (int)$this->config->getUserValue(
			$uid,
			Application::APP_ID,
			self::PREF_SHARE_NOTIFIED_PREFIX . $playlistId,
			'0',
		);
		if ($last <= 0) {
			return false;
		}
		return ($this->timeFactory->getTime() - $last) < self::SHARE_NOTIFY_DEDUPE_SECONDS;
	}
}
