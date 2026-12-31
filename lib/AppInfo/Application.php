<?php

declare(strict_types=1);

namespace OCA\AudioCheck\AppInfo;

use OCP\Lock\ILockingProvider;
use OCP\Files\IRootFolder;
use OCP\App\IAppManager;
use OCA\AudioCheck\Service\UpgradeBackupService;
use OCA\AudioCheck\Repair\BackupBeforeUpdate;
use OCA\AudioCheck\BackgroundJob\ScanJob;
use OCA\AudioCheck\Command\Scan as ScanCommand;
use OCA\AudioCheck\Dashboard\ContinueWidget;
use OCA\AudioCheck\Listener\BeforeTemplateRenderedListener;
use OCA\AudioCheck\Listener\GroupDeletedListener;
use OCA\AudioCheck\Listener\NodeEventListener;
use OCA\AudioCheck\Listener\UserDeletedListener;
use OCA\AudioCheck\Middleware\AppAccessMiddleware;
use OCA\AudioCheck\Repair\EnsureAudioCheckSchema;
use OCA\AudioCheck\Repair\UninstallDropTables;
use OCA\AudioCheck\Activity\Provider as ActivityProvider;
use OCA\AudioCheck\Notification\Notifier;
use OCA\AudioCheck\Search\AudioSearchProvider;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\ArchiveService;
use OCA\AudioCheck\Service\BookmarkService;
use OCA\AudioCheck\Service\ContinuityService;
use OCA\AudioCheck\Service\PlaylistShareService;
use OCA\AudioCheck\Service\ShareNotificationService;
use OCA\AudioCheck\Support\NavGate;
use OCA\AudioCheck\Service\AppIconService;
use OCA\AudioCheck\Service\CoverService;
use OCA\AudioCheck\Service\FileAccessService;
use OCA\AudioCheck\Service\InstanceBrandService;
use OCA\AudioCheck\Service\LibraryService;
use OCA\AudioCheck\Service\MetadataService;
use OCA\AudioCheck\Service\PlaybackStateService;
use OCA\AudioCheck\Service\PlayQueueService;
use OCA\AudioCheck\Service\PlaylistService;
use OCA\AudioCheck\Service\RateLimitService;
use OCA\AudioCheck\Service\ScanService;
use OCA\AudioCheck\Service\StreamResponseFactory;
use OCA\AudioCheck\Service\UserPrefsService;
use OCA\AudioCheck\Settings\AdminSettings;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\L10N\IFactory;
use OCP\User\Events\UserDeletedEvent;
use OCP\Util;
use OCA\AudioCheck\Repair\VerifyDeployedTree;

// Bundled splitbrain/phpQRCode lives under lib/Vendor. Nextcloud only autoloads
// OCA\* classes, so map the vendored prefix here (IN-07 pairing QR).
spl_autoload_register(static function (string $class): void {
	$prefix = 'splitbrain\\phpQRCode\\';
	if (str_starts_with($class, $prefix)) {
		$file = __DIR__ . '/../Vendor/splitbrain/phpQRCode/'
			. str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($file)) {
			require_once $file;
		}
	}
}, true, false);

class Application extends App implements IBootstrap
{
	public const APP_ID = 'audiocheck';

	public function __construct()
	{
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void
	{
		$context->registerService(VerifyDeployedTree::class, function ($c): VerifyDeployedTree {
			return new VerifyDeployedTree();
		});
		$context->registerService(AccessControlService::class, function ($c): AccessControlService {
			return new AccessControlService(
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(InstanceBrandService::class, function ($c): InstanceBrandService {
			return new InstanceBrandService($c->query(\OCP\IConfig::class));
		});
		$context->registerService(AppAccessMiddleware::class, function ($c): AppAccessMiddleware {
			return new AppAccessMiddleware(
				$c->query(\OCP\IUserSession::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\IRequest::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(IFactory::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(InstanceBrandService::class),
			);
		});
		$context->registerMiddleware(AppAccessMiddleware::class);

		$context->registerService(RateLimitService::class, function ($c): RateLimitService {
			return new RateLimitService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\Lock\ILockingProvider::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(FileAccessService::class, function ($c): FileAccessService {
			return new FileAccessService(
				$c->query(\OCP\Files\IRootFolder::class),
				$c->query(\OCP\Encryption\IManager::class),
				$c->query(\OCP\IConfig::class),
			);
		});

		$context->registerService(StreamResponseFactory::class, fn ($c) => new StreamResponseFactory($c->query(FileAccessService::class)));

		$context->registerService(MetadataService::class, function ($c): MetadataService {
			return new MetadataService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(FileAccessService::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(CoverService::class, function ($c): CoverService {
			return new CoverService(
				$c->query(\OCP\Files\IAppData::class),
				$c->query(FileAccessService::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\IDBConnection::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(ScanService::class, function ($c): ScanService {
			return new ScanService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(FileAccessService::class),
				$c->query(MetadataService::class),
				$c->query(CoverService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(ShareNotificationService::class),
				$c->query(BookmarkService::class),
			);
		});

		$context->registerService(LibraryService::class, function ($c): LibraryService {
			return new LibraryService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(FileAccessService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCP\ITagManager::class),
				$c->query(\OCP\SystemTag\ISystemTagManager::class),
				$c->query(\OCP\SystemTag\ISystemTagObjectMapper::class),
				$c->query(PlaybackStateService::class),
			);
		});

		$context->registerService(PlaybackStateService::class, function ($c): PlaybackStateService {
			return new PlaybackStateService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(FileAccessService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCP\IConfig::class),
			);
		});

		$context->registerService(PlayQueueService::class, function ($c): PlayQueueService {
			return new PlayQueueService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(LibraryService::class),
				$c->query(PlaybackStateService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			);
		});

		$context->registerService(PlaylistService::class, function ($c): PlaylistService {
			return new PlaylistService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(FileAccessService::class),
				$c->query(LibraryService::class),
				$c->query(PlaybackStateService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(PlaylistShareService::class),
			);
		});

		$context->registerService(UserPrefsService::class, fn ($c) => new UserPrefsService(
			$c->query(\OCP\IConfig::class),
			$c->query(PlaybackStateService::class),
			$c->query(\OCP\Defaults::class),
			$c->query(\Psr\Log\LoggerInterface::class),
		));

		$context->registerService(ArchiveService::class, fn ($c) => new ArchiveService(
			$c->query(\OCP\IDBConnection::class),
			$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
		));

		$context->registerService(BookmarkService::class, fn ($c) => new BookmarkService(
			$c->query(\OCP\IDBConnection::class),
			$c->query(FileAccessService::class),
			$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			$c->query(\Psr\Log\LoggerInterface::class),
		));

		$context->registerService(ShareNotificationService::class, fn ($c) => new ShareNotificationService(
			$c->query(\OCP\Notification\IManager::class),
			$c->query(\OCP\Activity\IManager::class),
			$c->query(\OCP\IUserManager::class),
			$c->query(\OCP\IGroupManager::class),
			$c->query(\OCP\IConfig::class),
			$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			$c->query(AccessControlService::class),
			$c->query(\Psr\Log\LoggerInterface::class),
		));

		$context->registerService(PlaylistShareService::class, fn ($c) => new PlaylistShareService(
			$c->query(\OCP\IDBConnection::class),
			$c->query(\OCP\IUserManager::class),
			$c->query(\OCP\IGroupManager::class),
			$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			$c->query(ShareNotificationService::class),
			$c->query(\Psr\Log\LoggerInterface::class),
		));

		$context->registerService(ContinuityService::class, fn ($c) => new ContinuityService(
			$c->query(\OCP\IDBConnection::class),
			$c->query(UserPrefsService::class),
			$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			$c->query(ILockingProvider::class),
		));

		$context->registerService(\OCA\AudioCheck\BackgroundJob\BookmarkIdentityRepairJob::class, fn ($c) => new \OCA\AudioCheck\BackgroundJob\BookmarkIdentityRepairJob(
			$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			$c->query(BookmarkService::class),
			$c->query(ILockingProvider::class),
			$c->query(\Psr\Log\LoggerInterface::class),
		));

		$context->registerService(\OCA\AudioCheck\BackgroundJob\ContinuityRetentionJob::class, fn ($c) => new \OCA\AudioCheck\BackgroundJob\ContinuityRetentionJob(
			$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			$c->query(ContinuityService::class),
			$c->query(ILockingProvider::class),
			$c->query(\Psr\Log\LoggerInterface::class),
		));

		$context->registerSearchProvider(AudioSearchProvider::class);
		$context->registerNotifierService(Notifier::class);

		$context->registerService(EnsureAudioCheckSchema::class, function ($c): EnsureAudioCheckSchema {
			return new EnsureAudioCheckSchema(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
			);
		});

		$context->registerService(UninstallDropTables::class, function ($c): UninstallDropTables {
			return new UninstallDropTables(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(IRootFolder::class),
			);
		});
		$context->registerService(UpgradeBackupService::class, function ($c): UpgradeBackupService {
			return new UpgradeBackupService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(IRootFolder::class),
				$c->query(IAppManager::class),
				$c->query(ILockingProvider::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(BackupBeforeUpdate::class, function ($c): BackupBeforeUpdate {
			return new BackupBeforeUpdate(
				$c->query(UpgradeBackupService::class),
			);
		});


		$context->registerService(AppIconService::class, function ($c): AppIconService {
			return new AppIconService(
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\OCP\App\IAppManager::class),
			);
		});

		$context->registerService(ContinueWidget::class, function ($c): ContinueWidget {
			return new ContinueWidget(
				$c->query(\OCP\IL10N::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(PlaybackStateService::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(AppIconService::class),
			);
		});

		$context->registerDashboardWidget(ContinueWidget::class);

		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, GroupDeletedListener::class);
		$context->registerEventListener(BeforeTemplateRenderedEvent::class, BeforeTemplateRenderedListener::class, -100);
		$context->registerEventListener(NodeCreatedEvent::class, NodeEventListener::class);
		$context->registerEventListener(NodeWrittenEvent::class, NodeEventListener::class);
		$context->registerEventListener(NodeDeletedEvent::class, NodeEventListener::class);
		$context->registerEventListener(NodeRenamedEvent::class, NodeEventListener::class);
		$context->registerEventListener(NodeCopiedEvent::class, NodeEventListener::class);

		$context->registerService(ScanCommand::class, fn ($c) => new ScanCommand(
			$c->query(ScanService::class),
			$c->query(\OCP\IUserManager::class),
		));

		$context->registerService(\OCA\AudioCheck\BackgroundJob\ScanSchedulerJob::class, fn ($c) => new \OCA\AudioCheck\BackgroundJob\ScanSchedulerJob(
			$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			$c->query(ScanService::class),
			$c->query(ILockingProvider::class),
			$c->query(\Psr\Log\LoggerInterface::class),
		));

		// ── Config & data transfer (test → production) ──────────────────
		$context->registerService(\OCA\AudioCheck\ConfigTransfer\TransferManifest::class, fn () => new \OCA\AudioCheck\ConfigTransfer\TransferManifest());
		$context->registerService(\OCA\AudioCheck\ConfigTransfer\TransferHooks::class, function ($c): \OCA\AudioCheck\ConfigTransfer\TransferHooks {
			return new \OCA\AudioCheck\ConfigTransfer\TransferHooks(
				$c->query(AccessControlService::class),
				$c->query(UpgradeBackupService::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\AudioCheck\ConfigTransfer\TransferPendingStore::class, fn ($c) => new \OCA\AudioCheck\ConfigTransfer\TransferPendingStore($c->query(IRootFolder::class), $c->query(\OCP\IConfig::class), 'audiocheck',
			$c->query(\Psr\Log\LoggerInterface::class),
		));
		$context->registerService(\OCA\AudioCheck\ConfigTransfer\TransferReceiptStore::class, fn ($c) => new \OCA\AudioCheck\ConfigTransfer\TransferReceiptStore($c->query(\OCP\IConfig::class), 'audiocheck'));
		$context->registerService(\OCA\AudioCheck\ConfigTransfer\TransferService::class, function ($c): \OCA\AudioCheck\ConfigTransfer\TransferService {
			return new \OCA\AudioCheck\ConfigTransfer\TransferService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(IRootFolder::class),
				$c->query(IAppManager::class),
				$c->query(ILockingProvider::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCA\AudioCheck\ConfigTransfer\TransferManifest::class),
				$c->query(\OCA\AudioCheck\ConfigTransfer\TransferHooks::class),
				$c->query(\OCA\AudioCheck\ConfigTransfer\TransferPendingStore::class),
				$c->query(\OCA\AudioCheck\ConfigTransfer\TransferReceiptStore::class),
				'audiocheck',
				$c->query(\OCP\IAppConfig::class),
			);
		});
		$context->registerService(\OCA\AudioCheck\BackgroundJob\TransferApplyJob::class, function ($c): \OCA\AudioCheck\BackgroundJob\TransferApplyJob {
			return new \OCA\AudioCheck\BackgroundJob\TransferApplyJob(
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCA\AudioCheck\ConfigTransfer\TransferService::class),
				$c->query(ILockingProvider::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\AudioCheck\Controller\TransferApiController::class, function ($c): \OCA\AudioCheck\Controller\TransferApiController {
			return new \OCA\AudioCheck\Controller\TransferApiController(
				'audiocheck',
				$c->query(\OCP\IRequest::class),
				$c->query(\OCA\AudioCheck\ConfigTransfer\TransferHooks::class),
				$c->query(\OCA\AudioCheck\ConfigTransfer\TransferService::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
				$c->query(\OCP\Security\Bruteforce\IThrottler::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(IFactory::class),
			);
		});
	}

	public function boot(IBootContext $context): void
	{
		$app = $context->getAppContainer();
		// The predicate runs lazily inside NavigationManager::init() — after
		// basic-auth login on OCS requests. An eager check here sees no user.
		NavGate::register(
			$app,
			'audiocheck.page.index',
			'app.svg',
			'AudioCheck',
			12,
			static fn(string $uid): bool => $app->get(AccessControlService::class)->canUseApp($uid),
		);
		$user = $app->get(\OCP\IUserSession::class)->getUser();
		if ($user !== null && $app->get(AccessControlService::class)->canUseApp($user->getUID())) {
			Util::addScript(self::APP_ID, 'files-action', 'files');
			Util::addScript(self::APP_ID, 'dashboard', 'dashboard');
		}

		try {
			$context->getServerContainer()->get(\OCP\Activity\IManager::class)
				->registerProvider(ActivityProvider::class);
		} catch (\Throwable) {
			// Activity app absent/disabled — events are best-effort.
		}
	}
}
