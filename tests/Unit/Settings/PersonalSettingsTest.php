<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Settings;

use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\PlaybackStateService;
use OCA\AudioCheck\Service\UserPrefsService;
use OCA\AudioCheck\Settings\PersonalSettings;
use OCA\AudioCheck\Support\MobileAppLinks;
use OCP\Defaults;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

/**
 * SPEC IN-08 personal settings section: admin access policy wins (IN-08-AC-2),
 * the form renders the persisted preferences, and IN-07 pairing carries the
 * trusted base URL only (never credentials, a token or the user name).
 */
final class PersonalSettingsTest extends TestCase
{
	private const BASE_URL = 'https://cloud.example.com/nextcloud';

	/**
	 * @param array<string, mixed> $prefs
	 * @return array{0: ?string, 1: array<string, mixed>, 2: UserPrefsService&\PHPUnit\Framework\MockObject\MockObject}
	 */
	private function section(bool $hasAccess, array $prefs = [], string $baseUrl = self::BASE_URL): array
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('canUseApp')->willReturn($hasAccess);

		$prefsService = $this->createMock(UserPrefsService::class);
		if ($hasAccess) {
			$prefsService->expects(self::once())->method('getPrefs')->with('alice')->willReturn($prefs);
		} else {
			$prefsService->expects(self::never())->method('getPrefs');
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getBaseUrl')->willReturn($baseUrl);
		$urls->method('linkToRoute')->willReturnCallback(static fn (string $route): string => '/route/' . $route);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);

		$settings = new PersonalSettings($access, $prefsService, $urls, $session, $factory, new MobileAppLinks());
		return [$settings->getSection(), $settings->getForm()->getParams(), $prefsService];
	}

	public function testNoAccessHidesTheSectionAndNeverReadsPrefs(): void
	{
		[$section, $params] = $this->section(false);
		self::assertNull($section, 'IN-08-AC-2: the section does not render without access');
		self::assertFalse($params['hasAccess']);
		self::assertFalse($params['continuityEnabled']);
		self::assertArrayNotHasKey('pairingDeepLink', $params, 'a denied user gets no pairing payload');
	}

	public function testAccessRendersTheContinuityOptInWithEndpoints(): void
	{
		[$section, $params] = $this->section(true, ['continuityEnabled' => true]);
		self::assertSame('additional', $section);
		self::assertTrue($params['hasAccess']);
		self::assertTrue($params['continuityEnabled']);
		self::assertSame('/route/audiocheck.api.getContinuity', $params['syncUrl']);
		self::assertSame('/route/audiocheck.api.deleteContinuity', $params['deleteUrl']);
		self::assertSame('/route/audiocheck.api.savePrefs', $params['saveUrl']);
	}

	public function testPersistedPreferencesArePassedToTheForm(): void
	{
		[, $params] = $this->section(true, [
			'resumeOnOpen' => false,
			'showGlobalMiniPlayer' => true,
			'continuityEnabled' => true,
			'defaultTrackSort' => 'artist',
			'defaultCollectionSort' => 'title',
		]);
		self::assertFalse($params['resumeOnOpen']);
		self::assertTrue($params['showGlobalMiniPlayer']);
		self::assertTrue($params['continuityEnabled']);
		self::assertSame('artist', $params['defaultTrackSort']);
		self::assertSame('title', $params['defaultCollectionSort']);
	}

	public function testSortRostersAreTheServiceAllowlists(): void
	{
		[, $params] = $this->section(true);
		self::assertSame(
			UserPrefsService::TRACK_SORT_ALLOWLIST,
			array_column($params['trackSortOptions'], 'value'),
		);
		self::assertSame(
			UserPrefsService::COLLECTION_SORT_ALLOWLIST,
			array_column($params['collectionSortOptions'], 'value'),
		);
	}

	public function testPairingPayloadUsesTheTrustedBaseUrlOnly(): void
	{
		[, $params] = $this->section(true, [], self::BASE_URL . '/');
		self::assertSame(self::BASE_URL, $params['serverUrl']);
		self::assertSame(
			'audiocheck://login?server=' . rawurlencode(self::BASE_URL),
			$params['pairingDeepLink'],
		);
	}

	public function testPairingPayloadCarriesNoCredentialsTokenOrUserName(): void
	{
		[, $params] = $this->section(true, ['continuityEnabled' => true]);
		$payload = (string)$params['pairingDeepLink'];
		foreach (['alice', '@', 'password', 'token', 'appPassword', 'secret'] as $forbidden) {
			self::assertStringNotContainsString($forbidden, $payload, 'IN-07-AC-3/TH-14: ' . $forbidden);
		}
		self::assertStringStartsWith('audiocheck://login?server=', $payload);
	}

	public function testInvalidSortIsRejectedByTheServiceTheFormPostsTo(): void
	{
		$stored = ['default_track_sort' => 'title'];
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			fn (string $user, string $app, string $key, string $default = ''): string => $stored[$key] ?? $default,
		);
		$config->method('setUserValue')->willReturnCallback(
			function (string $user, string $app, string $key, string $value): void {
				$stored[$key] = $value;
			},
		);
		$playback = $this->createMock(PlaybackStateService::class);
		$defaults = $this->createMock(Defaults::class);
		$service = new UserPrefsService($config, $playback, $defaults);

		try {
			$service->savePrefs('alice', ['defaultTrackSort' => 'played']);
			self::fail('IN-08-AC-3: an invalid sort must be rejected');
		} catch (ValidationException) {
			self::addToAssertionCount(1);
		}
		self::assertSame('title', $stored['default_track_sort'], 'the old value is kept');
	}
}
