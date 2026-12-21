<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Activity;

use OCA\AudioCheck\Activity\Provider;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

/** IN-04 / BE-06: activity provider parses `playlist_shared` and rejects the rest. */
final class ProviderTest extends TestCase
{
	private Provider $provider;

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
			static fn (string $route, array $params = []): string => 'https://cloud.example/' . $route . '?' . http_build_query($params),
		);
		$url->method('imagePath')->willReturn('/apps/audiocheck/img/app.svg');
		$url->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.example' . $path);

		$users = $this->createMock(IUserManager::class);
		$users->method('getDisplayName')->willReturnCallback(
			static fn (string $uid): ?string => $uid === 'alice' ? 'Alice' : null,
		);

		$this->provider = new Provider($factory, $url, $users);
	}

	public function testParsesPlaylistShared(): void
	{
		$event = $this->event('audiocheck', 'playlist_shared', ['playlist' => 'Road trip', 'owner' => 'alice'], 7);
		$event->expects($this->once())
			->method('setParsedSubject')
			->with('Playlist "Road trip" was shared with you by Alice.')
			->willReturnSelf();
		$event->expects($this->once())
			->method('setLink')
			->with('https://cloud.example/audiocheck.page.playlist?id=7')
			->willReturnSelf();

		self::assertSame($event, $this->provider->parse('en', $event));
	}

	public function testRejectsForeignApp(): void
	{
		$this->expectException(UnknownActivityException::class);
		$this->provider->parse('en', $this->event('otherapp', 'playlist_shared', ['playlist' => 'X', 'owner' => 'alice'], 7));
	}

	public function testRejectsUnknownSubject(): void
	{
		$this->expectException(UnknownActivityException::class);
		$this->provider->parse('en', $this->event('audiocheck', 'scan_failed', ['library' => '/Music'], 0));
	}

	public function testRejectsMissingParametersOrObject(): void
	{
		$this->expectException(UnknownActivityException::class);
		$this->provider->parse('en', $this->event('audiocheck', 'playlist_shared', [], 0));
	}

	private function event(string $app, string $subject, array $params, int $objectId): IEvent
	{
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn($app);
		$event->method('getSubject')->willReturn($subject);
		$event->method('getSubjectParameters')->willReturn($params);
		$event->method('getObjectId')->willReturn($objectId);
		$event->method('getAuthor')->willReturn('alice');
		$event->method('setIcon')->willReturnSelf();
		return $event;
	}
}
