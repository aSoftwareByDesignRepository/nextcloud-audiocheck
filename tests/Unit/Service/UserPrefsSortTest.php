<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\PlaybackStateService;
use OCA\AudioCheck\Service\UserPrefsService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * UX-01 / BE-03 (US-015): default sort preference.
 * - Roster: tracks and collections share title|added|artist (the service
 *   allowlist is the single authority — PersonalSettings renders it verbatim).
 * - Defaults: tracks 'title', collections 'added' (spec contract).
 * - Invalid write → ValidationException (422 invalid_input, app convention,
 *   matrix DEV-8) and nothing is stored.
 * - Corrupt stored value → falls back to the default + one debug line (AC-4).
 */
final class UserPrefsSortTest extends TestCase
{
	/** @var array<string, string> */
	private array $store = [];

	private LoggerInterface $logger;

	/** @var list<string> */
	private array $debugLines = [];

	private function service(): UserPrefsService
	{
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

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->method('debug')->willReturnCallback(function (string $message): void {
			$this->debugLines[] = $message;
		});

		return new UserPrefsService($config, $playback, null, $this->logger);
	}

	public function testAllowlistRostersMatchTheSpec(): void
	{
		self::assertSame(['title', 'added', 'artist', 'track'], UserPrefsService::TRACK_SORT_ALLOWLIST);
		self::assertSame(['title', 'added', 'artist'], UserPrefsService::COLLECTION_SORT_ALLOWLIST);
	}

	public function testDefaultsWhenUnset(): void
	{
		$svc = $this->service();
		$prefs = $svc->getPrefs('alice');
		self::assertSame('title', $prefs['defaultTrackSort'], 'US-015: tracks default = title');
		self::assertSame('added', $prefs['defaultCollectionSort'], 'US-015: collections default = recently added');
		self::assertSame('title', $svc->defaultTrackSort('alice'));
		self::assertSame('added', $svc->defaultCollectionSort('alice'));
	}

	public function testSavePersistsAllowlistedSorts(): void
	{
		$svc = $this->service();
		$prefs = $svc->savePrefs('alice', [
			'defaultTrackSort' => 'artist',
			'defaultCollectionSort' => 'title',
		]);
		self::assertSame('artist', $prefs['defaultTrackSort']);
		self::assertSame('title', $prefs['defaultCollectionSort']);
		self::assertSame('artist', $this->store['alice|default_track_sort'] ?? null);
		self::assertSame('title', $this->store['alice|default_collection_sort'] ?? null);
		// Persisted across "relaunch" (a fresh read path).
		self::assertSame('artist', $svc->defaultTrackSort('alice'));
		self::assertSame('title', $svc->defaultCollectionSort('alice'));
	}

	/**
	 * @dataProvider invalidSortProvider
	 */
	public function testInvalidSortIsRejectedWithValidationException(mixed $bad): void
	{
		$svc = $this->service();
		try {
			$svc->savePrefs('alice', ['defaultTrackSort' => $bad]);
			self::fail('defaultTrackSort=' . json_encode($bad) . ' must be rejected (DEV-8: 422 invalid_input)');
		} catch (ValidationException $e) {
			self::assertSame(['defaultTrackSort' => 'invalid_value'], $e->getFields());
		}
		self::assertArrayNotHasKey('alice|default_track_sort', $this->store, 'a rejected write must not be stored');
		self::assertSame('title', $svc->defaultTrackSort('alice'));
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalidSortProvider(): array
	{
		return [
			'legacy played' => ['played'],
			'unknown' => ['random'],
			'wrong case' => ['Title'],
			'int' => [1],
			'null' => [null],
			'array' => [['title']],
			'empty string' => [''],
		];
	}

	public function testInvalidCollectionSortIsRejected(): void
	{
		$svc = $this->service();
		try {
			$svc->savePrefs('alice', ['defaultCollectionSort' => 'played']);
			self::fail('an invalid collection sort must be rejected');
		} catch (ValidationException $e) {
			self::assertSame(['defaultCollectionSort' => 'invalid_value'], $e->getFields());
		}
		self::assertArrayNotHasKey('alice|default_collection_sort', $this->store);
	}

	public function testCorruptStoredValueFallsBackAndLogsOneDebugLine(): void
	{
		$this->store['alice|default_track_sort'] = 'played';
		$this->store['alice|default_collection_sort'] = 'garbage';
		$svc = $this->service();

		self::assertSame('title', $svc->defaultTrackSort('alice'), 'AC-4: tracks fall back to title');
		self::assertSame('added', $svc->defaultCollectionSort('alice'), 'AC-4: collections fall back to added');
		self::assertCount(2, $this->debugLines, 'one debug line per corrupt read');
	}

	public function testPerUserScoping(): void
	{
		$svc = $this->service();
		$svc->savePrefs('alice', ['defaultTrackSort' => 'artist']);
		self::assertSame('title', $svc->defaultTrackSort('bob'), 'another user keeps the default');
	}
}
