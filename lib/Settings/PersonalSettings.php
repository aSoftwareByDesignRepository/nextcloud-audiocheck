<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Settings;

use OCA\AudioCheck\AppInfo\Application;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\UserPrefsService;
use OCA\AudioCheck\Support\MobileAppLinks;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Settings\ISettings;

/**
 * Personal settings section (SPEC IN-08) and the device-pairing payload (IN-07).
 *
 * Contracts kept here:
 * - IN-08-AC-2: the admin access policy wins — users without app access get no
 *   section and no preferences are ever read for them.
 * - IN-07-AC-3 / TH-14: the pairing deep link carries ONLY the trusted base URL
 *   (IURLGenerator::getBaseUrl, trailing slash stripped). Never credentials, a
 *   token, or the user name.
 */
class PersonalSettings implements ISettings
{
	public function __construct(
		private AccessControlService $access,
		private UserPrefsService $prefs,
		private IURLGenerator $urls,
		private IUserSession $session,
		private IFactory $l10nFactory,
		private MobileAppLinks $links,
	) {
	}

	public function getForm(): TemplateResponse
	{
		$userId = $this->session->getUser()?->getUID() ?? '';
		if ($userId === '' || !$this->access->canUseApp($userId)) {
			// Inert form: the template renders nothing and getPrefs() is never hit.
			return new TemplateResponse(Application::APP_ID, 'personal-settings', [
				'hasAccess' => false,
				'continuityEnabled' => false,
			], '');
		}

		$l10n = $this->l10nFactory->get(Application::APP_ID);
		$prefs = $this->prefs->getPrefs($userId);
		$serverUrl = rtrim($this->urls->getBaseUrl(), '/');

		return new TemplateResponse(Application::APP_ID, 'personal-settings', [
			'hasAccess' => true,
			'continuityEnabled' => (bool)($prefs['continuityEnabled'] ?? false),
			'resumeOnOpen' => (bool)($prefs['resumeOnOpen'] ?? true),
			'showGlobalMiniPlayer' => (bool)($prefs['showGlobalMiniPlayer'] ?? false),
			'defaultTrackSort' => $this->allowedSort(
				$prefs['defaultTrackSort'] ?? null,
				UserPrefsService::TRACK_SORT_ALLOWLIST,
			),
			'defaultCollectionSort' => $this->allowedSort(
				$prefs['defaultCollectionSort'] ?? null,
				UserPrefsService::COLLECTION_SORT_ALLOWLIST,
			),
			'trackSortOptions' => $this->sortOptions(UserPrefsService::TRACK_SORT_ALLOWLIST, $l10n),
			'collectionSortOptions' => $this->sortOptions(UserPrefsService::COLLECTION_SORT_ALLOWLIST, $l10n),
			'saveUrl' => $this->urls->linkToRoute('audiocheck.api.savePrefs'),
			'syncUrl' => $this->urls->linkToRoute('audiocheck.api.getContinuity'),
			'deleteUrl' => $this->urls->linkToRoute('audiocheck.api.deleteContinuity'),
			'serverUrl' => $serverUrl,
			'pairingDeepLink' => 'audiocheck://login?server=' . rawurlencode($serverUrl),
			'appUrl' => $this->urls->linkToRoute('audiocheck.page.index'),
			'mobileUrl' => $this->urls->linkToRoute('audiocheck.page.getTheApp'),
			'playStoreUrl' => $this->links->playStoreUrl(),
			'playStoreListed' => $this->links->playListed(),
		], '');
	}

	public function getSection(): ?string
	{
		$user = $this->session->getUser();
		if ($user === null || !$this->access->canUseApp($user->getUID())) {
			return null;
		}
		return 'additional';
	}

	public function getPriority(): int
	{
		return 50;
	}

	/**
	 * Persisted value wins only while it is still on the allowlist; anything
	 * else falls back to the first allowlist entry (same authority as the
	 * server-side validator — the UI never renders an impossible option).
	 *
	 * @param list<string> $allowlist
	 */
	private function allowedSort(mixed $stored, array $allowlist): string
	{
		if (is_string($stored) && in_array($stored, $allowlist, true)) {
			return $stored;
		}
		return $allowlist[0] ?? '';
	}

	/**
	 * @param list<string> $allowlist
	 * @return list<array{value:string,label:string}>
	 */
	private function sortOptions(array $allowlist, IL10N $l10n): array
	{
		$labels = [
			'title' => $l10n->t('Title'),
			'added' => $l10n->t('Recently added'),
			'artist' => $l10n->t('Artist'),
			'played' => $l10n->t('Recently played'),
			'track' => $l10n->t('Book order'),
		];
		$options = [];
		foreach ($allowlist as $value) {
			$options[] = ['value' => $value, 'label' => $labels[$value] ?? $value];
		}
		return $options;
	}
}
