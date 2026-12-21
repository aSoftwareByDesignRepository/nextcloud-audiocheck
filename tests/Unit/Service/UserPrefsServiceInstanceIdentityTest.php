<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Service\PlaybackStateService;
use OCA\AudioCheck\Service\UserPrefsService;
use OCP\Defaults;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * BE-17 / RI-01 (decision 20261220-server-identity-continuity): the prefs
 * payload carries a stable, non-reversible instance fingerprint plus a
 * sanitized theming name. The raw instanceid is NEVER sent.
 */
final class UserPrefsServiceInstanceIdentityTest extends TestCase
{
	private function service(string $instanceId = 'instance-secret-0123456789abcdef', ?string $name = 'My Cloud', bool $withDefaults = true): UserPrefsService
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static fn (string $user, string $app, string $key, string $default = ''): string => $default,
		);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, $default = '') => $key === 'instanceid' ? $instanceId : $default,
		);
		$playback = $this->createMock(PlaybackStateService::class);
		$playback->method('getDefaultSpeed')->willReturn(100);
		$playback->method('getDefaultVolume')->willReturn(100);
		$playback->method('getListenedThresholdPercent')->willReturn(95);
		$defaults = null;
		if ($withDefaults) {
			$defaults = $this->createMock(Defaults::class);
			$defaults->method('getName')->willReturn((string)$name);
		}

		return new UserPrefsService($config, $playback, $defaults);
	}

	public function testFingerprintIsTruncatedSha256OfInstanceId(): void
	{
		$instanceId = 'instance-secret-0123456789abcdef';
		$prefs = $this->service($instanceId)->getPrefs('alice');
		self::assertSame(
			substr(hash('sha256', $instanceId), 0, 32),
			$prefs['instanceFingerprint'],
		);
		self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string)$prefs['instanceFingerprint']);
	}

	public function testRawInstanceIdIsNeverInThePayload(): void
	{
		$instanceId = 'instance-secret-0123456789abcdef';
		$prefs = $this->service($instanceId)->getPrefs('alice');
		$flat = json_encode($prefs);
		self::assertStringNotContainsString($instanceId, (string)$flat, 'the raw instanceid must never be sent');
		self::assertStringNotContainsString('instance-secret', (string)$flat);
	}

	public function testFingerprintIsNullWithoutInstanceId(): void
	{
		$prefs = $this->service('')->getPrefs('alice');
		self::assertNull($prefs['instanceFingerprint'], 'legacy scoping stays alive when no instanceid exists');
	}

	public function testInstanceNameIsSanitized(): void
	{
		$prefs = $this->service('id-1', "  <b>Contoso</b>\nCloud\x00  ")->getPrefs('alice');
		self::assertSame('ContosoCloud', $prefs['instanceName']);
	}

	public function testInstanceNameIsNullWithoutDefaultsService(): void
	{
		$prefs = $this->service('id-1', null, false)->getPrefs('alice');
		self::assertNull($prefs['instanceName']);
		self::assertNotNull($prefs['instanceFingerprint'], 'the fingerprint does not depend on theming');
	}
}
