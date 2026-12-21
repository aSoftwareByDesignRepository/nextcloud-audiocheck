<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\PlaybackStateService;
use OCA\AudioCheck\Service\UserPrefsService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * Matrix F-15 / BE-03: savePrefs must validate the WHOLE payload before any
 * write. A request mixing a valid pref with an invalid sort must not leave
 * the valid pref half-saved — validation first, then writes.
 */
final class UserPrefsSaveAtomicityTest extends TestCase
{
	/** @var array<string, string> */
	private array $store = [];

	/** @var list<string> */
	private array $playbackWrites = [];

	private function service(): UserPrefsService
	{
		$this->store = [];
		$this->playbackWrites = [];
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			fn (string $user, string $app, string $key, string $default = ''): string => $this->store[$user . '|' . $key] ?? $default,
		);
		$config->method('setUserValue')->willReturnCallback(
			function (string $user, string $app, string $key, string $value): void {
				$this->store[$user . '|' . $key] = $value;
			},
		);
		$playback = $this->createMock(PlaybackStateService::class);
		$playback->method('getDefaultSpeed')->willReturn(100);
		$playback->method('getDefaultVolume')->willReturn(100);
		$playback->method('getListenedThresholdPercent')->willReturn(95);
		$playback->method('saveDefaultSpeed')->willReturnCallback(function (string $u, int $v): void {
			$this->playbackWrites[] = 'speed=' . $v;
		});
		$playback->method('saveDefaultVolume')->willReturnCallback(function (string $u, int $v): void {
			$this->playbackWrites[] = 'volume=' . $v;
		});
		$playback->method('saveListenedThresholdPercent')->willReturnCallback(function (string $u, int $v): void {
			$this->playbackWrites[] = 'threshold=' . $v;
		});

		return new UserPrefsService($config, $playback);
	}

	public function testInvalidSortBlocksAllWritesInTheSamePayload(): void
	{
		$svc = $this->service();
		try {
			$svc->savePrefs('alice', [
				'defaultSpeed' => 125,
				'resumeOnOpen' => false,
				'showGlobalMiniPlayer' => true,
				'defaultTrackSort' => 'played',
			]);
			self::fail('the invalid sort must reject the whole payload');
		} catch (ValidationException) {
			self::addToAssertionCount(1);
		}
		self::assertSame([], $this->playbackWrites, 'no playback pref may be written before validation completes');
		self::assertSame([], $this->store, 'no config pref may be written before validation completes');
	}

	public function testInvalidCollectionSortBlocksEvenAValidTrackSort(): void
	{
		$svc = $this->service();
		try {
			$svc->savePrefs('alice', [
				'defaultTrackSort' => 'artist',
				'defaultCollectionSort' => 'bogus',
			]);
			self::fail('the invalid collection sort must reject the whole payload');
		} catch (ValidationException) {
			self::addToAssertionCount(1);
		}
		self::assertSame([], $this->store, 'the valid track sort in the same payload must not be stored');
	}

	public function testFullyValidPayloadWritesEverything(): void
	{
		$svc = $this->service();
		$prefs = $svc->savePrefs('alice', [
			'defaultSpeed' => 150,
			'resumeOnOpen' => false,
			'defaultTrackSort' => 'added',
			'defaultCollectionSort' => 'artist',
			'continuityEnabled' => true,
		]);
		self::assertSame(['speed=150'], $this->playbackWrites);
		self::assertSame('0', $this->store['alice|resume_on_open'] ?? null);
		self::assertSame('added', $this->store['alice|default_track_sort'] ?? null);
		self::assertSame('artist', $this->store['alice|default_collection_sort'] ?? null);
		self::assertSame('1', $this->store['alice|continuity_enabled'] ?? null);
		self::assertTrue($prefs['continuityEnabled']);
	}
}
