<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Settings;

use OCA\AudioCheck\Service\UserPrefsService;
use OCA\AudioCheck\Support\MobileAppLinks;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Renders templates/personal-settings.php without the Nextcloud kernel.
 * Pins the IN-08 form contract and the IN-07 pairing payload (base URL only,
 * escaped, visible as text next to the QR).
 */
final class PersonalSettingsRenderTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		require_once dirname(__DIR__) . '/Support/template_stubs.php';
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	private function render(array $overrides = []): string
	{
		$_ = array_merge([
			'hasAccess' => true,
			'resumeOnOpen' => true,
			'showGlobalMiniPlayer' => false,
			'continuityEnabled' => true,
			'defaultTrackSort' => 'artist',
			'defaultCollectionSort' => 'title',
			'trackSortOptions' => [
				['value' => 'title', 'label' => 'Title'],
				['value' => 'added', 'label' => 'Recently added'],
				['value' => 'artist', 'label' => 'Artist'],
				['value' => 'track', 'label' => 'Book order'],
			],
			'collectionSortOptions' => [
				['value' => 'title', 'label' => 'Title'],
				['value' => 'added', 'label' => 'Recently added'],
				['value' => 'artist', 'label' => 'Artist'],
			],
			'serverUrl' => 'https://cloud.example.com/nextcloud',
			'pairingDeepLink' => 'audiocheck://login?server=' . rawurlencode('https://cloud.example.com/nextcloud'),
			'saveUrl' => '/index.php/apps/audiocheck/api/prefs',
			'requesttoken' => 'csrf-token-fixture',
			'appUrl' => '/index.php/apps/audiocheck/',
			'mobileUrl' => '/index.php/apps/audiocheck/get-the-app',
			'playStoreUrl' => MobileAppLinks::PLAY_STORE_URL,
			'playStoreListed' => true,
		], $overrides);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		ob_start();
		include dirname(__DIR__, 3) . '/templates/personal-settings.php';
		return (string)ob_get_clean();
	}

	public function testNoAccessRendersNothing(): void
	{
		self::assertSame('', $this->render(['hasAccess' => false]));
	}

	public function testFormPostsToTheExistingPrefsEndpointWithCsrfCapableJs(): void
	{
		$html = $this->render();
		self::assertStringContainsString('id="ac-personal-settings-form"', $html);
		self::assertStringContainsString('method="post"', $html);
		self::assertStringContainsString('action="/index.php/apps/audiocheck/api/prefs"', $html);
		self::assertStringContainsString('data-ac-prefs-url="/index.php/apps/audiocheck/api/prefs"', $html);
		self::assertStringContainsString('name="requesttoken" value="csrf-token-fixture"', $html);
		self::assertStringContainsString('id="ac-personal-save"', $html);
		self::assertStringContainsString('role="status"', $html);
	}

	public function testSortSelectsRenderTheAllowlistRosterAndTheStoredValue(): void
	{
		$html = $this->render();
		foreach (['ac-personal-track-sort' => UserPrefsService::TRACK_SORT_ALLOWLIST, 'ac-personal-collection-sort' => UserPrefsService::COLLECTION_SORT_ALLOWLIST] as $id => $allowlist) {
			self::assertSame(1, preg_match('/<select id="' . $id . '"[^>]*>(.*?)<\/select>/s', $html, $m), $id);
			preg_match_all('/value="([^"]+)"/', $m[1], $values);
			self::assertSame($allowlist, $values[1], $id);
		}
		self::assertMatchesRegularExpression('/id="ac-personal-track-sort"[^>]*data-ac-original="artist"/', $html);
		self::assertMatchesRegularExpression('/id="ac-personal-collection-sort"[^>]*data-ac-original="title"/', $html);
		self::assertMatchesRegularExpression('/id="ac-personal-track-sort"[^>]*data-ac-allowed="title,added,artist,track"/', $html);
		self::assertMatchesRegularExpression('/id="ac-personal-collection-sort"[^>]*data-ac-allowed="title,added,artist"/', $html);
	}

	public function testTogglesReflectTheStoredPreferences(): void
	{
		$html = $this->render();
		self::assertMatchesRegularExpression('/id="ac-personal-resume"[^>]*checked/', $html);
		self::assertDoesNotMatchRegularExpression('/id="ac-personal-mini-player"[^>]*checked/', $html);
		self::assertMatchesRegularExpression('/id="ac-personal-continuity"[^>]*checked/', $html);
		self::assertStringContainsString('id="ac-personal-continuity-note"', $html);
	}

	public function testPairingShowsTheQrPayloadAndTheUrlAsText(): void
	{
		$html = $this->render();
		self::assertMatchesRegularExpression('/id="ac-personal-qr"[^>]*data-ac-qr-payload="audiocheck:\/\/login\?server=https%3A%2F%2Fcloud\.example\.com%2Fnextcloud"/', $html);
		self::assertStringContainsString('<code id="ac-personal-pairing-link">audiocheck://login?server=https%3A%2F%2Fcloud.example.com%2Fnextcloud</code>', $html);
		self::assertStringContainsString('<code id="ac-personal-server-url">https://cloud.example.com/nextcloud</code>', $html);
	}

	public function testPairingTextIsEscapedAndCarriesNoAccountData(): void
	{
		$html = $this->render(['serverUrl' => 'https://cloud.example.com/"><script>alert(1)</script>']);
		self::assertStringNotContainsString('<script>alert(1)</script>', $html);
		self::assertStringContainsString('&lt;script&gt;', $html);
		foreach (['alice', 'password'] as $forbidden) {
			self::assertStringNotContainsString($forbidden, $html);
		}
		self::assertMatchesRegularExpression('/data-ac-qr-payload="[^"]*"/', $html);
		preg_match('/data-ac-qr-payload="([^"]*)"/', $html, $payload);
		self::assertStringNotContainsString('token', $payload[1]);
		self::assertStringNotContainsString('alice', $payload[1]);
	}

	public function testAppLinksComeFromTheServerAndHideTheStoreWhenUnlisted(): void
	{
		$html = $this->render();
		self::assertStringContainsString('href="/index.php/apps/audiocheck/"', $html);
		self::assertStringContainsString('rel="noopener noreferrer"', $html);
		self::assertStringContainsString(MobileAppLinks::PLAY_STORE_URL, $html);

		$unlisted = $this->render(['playStoreListed' => false]);
		self::assertStringNotContainsString(MobileAppLinks::PLAY_STORE_URL, $unlisted);
		self::assertStringContainsString('href="/index.php/apps/audiocheck/get-the-app"', $unlisted);
	}
}
