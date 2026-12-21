<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Notification;

use OCA\AudioCheck\Notification\Notifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\TestCase;

/** IN-04 / BE-06: the notifier renders only known subjects and drops removed ones. */
final class NotifierTest extends TestCase
{
	private Notifier $notifier;

	protected function setUp(): void
	{
		parent::setUp();
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters),
		);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);

		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params = []): string => 'https://cloud.example/' . $route . ($params !== [] ? '?' . http_build_query($params) : ''),
		);
		$url->method('imagePath')->willReturn('/apps/audiocheck/img/app.svg');
		$url->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.example' . $path);

		$users = $this->createMock(IUserManager::class);
		$users->method('getDisplayName')->willReturnCallback(
			static fn (string $uid): ?string => $uid === 'alice' ? 'Alice' : null,
		);

		$this->notifier = new Notifier($factory, $url, $users);
	}

	public function testIdentity(): void
	{
		self::assertSame('audiocheck', $this->notifier->getID());
		self::assertSame('AudioCheck', $this->notifier->getName());
	}

	public function testScanFailedNamesTheLibraryNotAStackTrace(): void
	{
		$notification = $this->notification('scan_failed', ['library' => '/Music'], 'scan', 'alice');
		$notification->expects($this->once())
			->method('setParsedSubject')
			->with('Scan of library "/Music" failed.')
			->willReturnSelf();
		$notification->expects($this->once())
			->method('setLink')
			->with('https://cloud.example/audiocheck.page.library')
			->willReturnSelf();

		self::assertSame($notification, $this->notifier->prepare($notification, 'en'));
	}

	public function testPlaylistSharedUsesOwnerDisplayNameAndPlaylistLink(): void
	{
		$notification = $this->notification(
			'playlist_shared',
			['playlist' => 'Road trip', 'owner' => 'alice', 'permission' => 2],
			'playlist',
			'7',
		);
		$notification->expects($this->once())
			->method('setParsedSubject')
			->with('Playlist "Road trip" was shared with you by Alice.')
			->willReturnSelf();
		$notification->expects($this->once())
			->method('setLink')
			->with('https://cloud.example/audiocheck.page.playlist?id=7')
			->willReturnSelf();

		$this->notifier->prepare($notification, 'en');
	}

	public function testUnknownSubjectIsMarkedProcessed(): void
	{
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier->prepare($this->notification('something_else', [], 'playlist', '7'), 'en');
	}

	public function testForeignAppIsUnknown(): void
	{
		$notification = $this->notification('scan_failed', ['library' => '/Music'], 'scan', 'alice', 'otherapp');
		$this->expectException(UnknownNotificationException::class);
		$this->notifier->prepare($notification, 'en');
	}

	public function testRemovedPlaylistNotificationIsMarkedProcessed(): void
	{
		$notification = $this->notification('playlist_shared', ['playlist' => 'Gone', 'owner' => 'alice'], 'playlist', '0');
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier->prepare($notification, 'en');
	}

	public function testMissingParametersAreMarkedProcessed(): void
	{
		$notification = $this->notification('playlist_shared', [], 'playlist', '7');
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier->prepare($notification, 'en');
	}

	/** TH-03: user input stays plain text; the notifier never emits an HTML rich subject. */
	public function testPlaylistNameIsRenderedAsPlainText(): void
	{
		$payload = '<img src=x onerror=alert(1)>';
		$notification = $this->notification(
			'playlist_shared',
			['playlist' => $payload, 'owner' => 'alice'],
			'playlist',
			'7',
		);
		$notification->expects($this->once())
			->method('setParsedSubject')
			->with('Playlist "' . $payload . '" was shared with you by Alice.')
			->willReturnSelf();
		$notification->expects($this->never())->method('setRichSubject');

		$this->notifier->prepare($notification, 'en');
	}

	public function testDeletedRecipientIsMarkedProcessed(): void
	{
		$notification = $this->notification('scan_failed', ['library' => '/Music'], 'scan', 'alice');
		$notification->method('getUser')->willReturn('ghost');
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->with('ghost')->willReturn(false);
		$users->method('getDisplayName')->willReturn(null);

		$l10n = $this->createMock(IL10N::class);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);
		$notifier = new Notifier($factory, $this->createMock(IURLGenerator::class), $users);

		$this->expectException(AlreadyProcessedException::class);
		$notifier->prepare($notification, 'en');
	}

	/** @param array<string, mixed> $params */
	private function notification(string $subject, array $params, string $objectType, string $objectId, string $app = 'audiocheck'): INotification
	{
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn($app);
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn($params);
		$notification->method('getObjectType')->willReturn($objectType);
		$notification->method('getObjectId')->willReturn($objectId);
		return $notification;
	}
}
