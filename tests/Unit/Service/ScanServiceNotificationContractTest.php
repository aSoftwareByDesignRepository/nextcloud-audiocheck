<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * IN-04 / BE-06: the scan-failure notification emission call-site must stay
 * wired inside the scanUser catch block (contract test — behavior is proven
 * by ShareNotificationServiceTest + the integration suite).
 */
final class ScanServiceNotificationContractTest extends TestCase
{
	private static function source(): string
	{
		$source = file_get_contents(dirname(__DIR__, 3) . '/lib/Service/ScanService.php');
		if ($source === false) {
			throw new \RuntimeException('ScanService.php unreadable');
		}
		return $source;
	}

	public function testScanServiceAcceptsOptionalNotificationService(): void
	{
		$source = self::source();
		$this->assertMatchesRegularExpression(
			'/private\s+\?ShareNotificationService\s+\$\w+\s*=\s*null/',
			$source,
			'ScanService must take ShareNotificationService as an OPTIONAL ctor param '
			. '(Application.php factory arity is pinned by ServiceContainerDiRegistrationTest).',
		);
	}

	public function testScanFailurePathEmitsNotification(): void
	{
		$source = self::source();
		// The catch block that writes idle+lastError must also notify.
		$this->assertMatchesRegularExpression(
			"/catch \(\\\\Throwable \\\$e\) \{\s*.*setStatus\(\\\$userId, self::STATUS_IDLE, mb_substr\(\\\$e->getMessage\(\).*notifyScanFailed/s",
			$source,
			'scanUser() catch must call ShareNotificationService::notifyScanFailed after setStatus.',
		);
		$this->assertStringContainsString('activeLibraryPath', $source);
	}

	public function testNotifierSubjectsAndObjectsStayAligned(): void
	{
		$source = file_get_contents(dirname(__DIR__, 3) . '/lib/Service/ShareNotificationService.php');
		$this->assertIsString($source);
		foreach (["SUBJECT_SCAN_FAILED = 'scan_failed'", "SUBJECT_PLAYLIST_SHARED = 'playlist_shared'", "OBJECT_PLAYLIST = 'playlist'"] as $needle) {
			$this->assertStringContainsString($needle, $source);
		}
	}
}
