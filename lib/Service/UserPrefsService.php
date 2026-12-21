<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Service;

use OCA\AudioCheck\AppInfo\Application;
use OCA\AudioCheck\Exception\ValidationException;
use OCP\Defaults;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

class UserPrefsService
{
	/**
	 * Sort values a user may store as the library default (UX-01 roster —
	 * `title | added | artist`, ordered as the Settings select renders them).
	 * This is the single authority: PersonalSettings renders exactly this
	 * list and savePrefs validates against it.
	 *
	 * @var list<string>
	 */
	public const TRACK_SORT_ALLOWLIST = ['title', 'added', 'artist', 'track'];

	/** @var list<string> */
	public const COLLECTION_SORT_ALLOWLIST = ['title', 'added', 'artist'];

	/** UX-01 fallbacks: tracks sort by title, collections by recently added. */
	public const DEFAULT_TRACK_SORT = 'title';
	public const DEFAULT_COLLECTION_SORT = 'added';

	/** BE-17: the mobile never receives the raw instanceid — only this prefix. */
	private const FINGERPRINT_LENGTH = 32;

	public function __construct(
		private IConfig $config,
		private PlaybackStateService $playback,
		private ?Defaults $defaults = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	public function getPrefs(string $userId): array
	{
		return [
			'defaultSpeed' => $this->playback->getDefaultSpeed($userId),
			'defaultVolume' => $this->playback->getDefaultVolume($userId),
			'resumeOnOpen' => $this->config->getUserValue($userId, Application::APP_ID, 'resume_on_open', '1') === '1',
			'showGlobalMiniPlayer' => $this->wantsGlobalMiniPlayer($userId),
			'scanSubfolders' => $this->config->getUserValue($userId, Application::APP_ID, 'scan_subfolders', '1') === '1',
			'listenedThresholdPercent' => $this->playback->getListenedThresholdPercent($userId),
			'continuityEnabled' => $this->wantsContinuity($userId),
			'defaultTrackSort' => $this->defaultTrackSort($userId),
			'defaultCollectionSort' => $this->defaultCollectionSort($userId),
			'instanceFingerprint' => $this->instanceFingerprint(),
			'instanceName' => $this->instanceName(),
			'mobile' => [
				'minApiVersion' => 1,
				'features' => [
					'offlineDownloads' => true,
					'chapters' => true,
					'playlists' => true,
					'librarySync' => true,
					// BE-09 capability matrix: advertised only once the
					// client surfaces for each feature actually ship.
					'archiveCollections' => false,
					'sharedPlaylists' => false,
					'continuitySync' => false,
					'defaultSort' => false,
				],
			],
		];
	}

	/**
	 * Whether the fixed mini-player may appear on Files / Photos / other apps.
	 * Default off — explicit opt-in so other apps keep an unobstructed bottom chrome.
	 */
	public function wantsGlobalMiniPlayer(string $userId): bool
	{
		return $this->config->getUserValue($userId, Application::APP_ID, 'show_global_mini_player', '0') === '1';
	}

	/**
	 * Cross-device continuity sync (IN-01) is opt-in — the server never
	 * assumes consent to mirror progress state.
	 */
	public function wantsContinuity(string $userId): bool
	{
		return self::coerceBool(
			$this->config->getUserValue($userId, Application::APP_ID, 'continuity_enabled', '0'),
		);
	}

	/**
	 * Stored default sort for track listings; a corrupt/unknown stored value
	 * falls back to the spec default and logs once (US-015-AC-4).
	 */
	public function defaultTrackSort(string $userId): string
	{
		return $this->readSort($userId, 'default_track_sort', self::TRACK_SORT_ALLOWLIST, self::DEFAULT_TRACK_SORT);
	}

	public function defaultCollectionSort(string $userId): string
	{
		return $this->readSort($userId, 'default_collection_sort', self::COLLECTION_SORT_ALLOWLIST, self::DEFAULT_COLLECTION_SORT);
	}

	/**
	 * BE-17 / RI-01: first 32 hex chars of sha256(instanceid) — stable across
	 * URLs and restarts, non-reversible, and never the raw id. Null when the
	 * instance has no id yet (keeps legacy account scoping alive).
	 */
	public function instanceFingerprint(): ?string
	{
		try {
			$instanceId = (string)$this->config->getSystemValue('instanceid', '');
		} catch (\Throwable) {
			return null;
		}
		if ($instanceId === '') {
			return null;
		}
		return substr(hash('sha256', $instanceId), 0, self::FINGERPRINT_LENGTH);
	}

	/**
	 * Sanitized theming name for the mobile session display: control
	 * characters and markup stripped, single-line, length-capped.
	 */
	public function instanceName(): ?string
	{
		if ($this->defaults === null) {
			return null;
		}
		try {
			$raw = $this->defaults->getName();
		} catch (\Throwable) {
			return null;
		}
		$clean = trim((string)preg_replace('/[\x00-\x1F\x7F]/', '', strip_tags($raw)));
		if ($clean === '') {
			return null;
		}
		return mb_substr($clean, 0, 255);
	}

	public function savePrefs(string $userId, array $payload): array
	{
		// ── Phase 1: validate the whole payload before any write (F-15).
		// A rejected sort must not leave earlier prefs half-saved.
		$trackSort = null;
		if (array_key_exists('defaultTrackSort', $payload)) {
			$trackSort = self::assertSortAllowed($payload['defaultTrackSort'], self::TRACK_SORT_ALLOWLIST, 'defaultTrackSort');
		}
		$collectionSort = null;
		if (array_key_exists('defaultCollectionSort', $payload)) {
			$collectionSort = self::assertSortAllowed($payload['defaultCollectionSort'], self::COLLECTION_SORT_ALLOWLIST, 'defaultCollectionSort');
		}

		// ── Phase 2: writes ──
		if (isset($payload['defaultSpeed'])) {
			$this->playback->saveDefaultSpeed($userId, (int)$payload['defaultSpeed']);
		}
		if (isset($payload['defaultVolume'])) {
			$this->playback->saveDefaultVolume($userId, (int)$payload['defaultVolume']);
		}
		if (array_key_exists('resumeOnOpen', $payload)) {
			$this->config->setUserValue(
				$userId,
				Application::APP_ID,
				'resume_on_open',
				self::coerceBool($payload['resumeOnOpen']) ? '1' : '0',
			);
		}
		if (array_key_exists('showGlobalMiniPlayer', $payload)) {
			$this->config->setUserValue(
				$userId,
				Application::APP_ID,
				'show_global_mini_player',
				self::coerceBool($payload['showGlobalMiniPlayer']) ? '1' : '0',
			);
		}
		if (array_key_exists('scanSubfolders', $payload)) {
			$this->config->setUserValue(
				$userId,
				Application::APP_ID,
				'scan_subfolders',
				self::coerceBool($payload['scanSubfolders']) ? '1' : '0',
			);
		}
		if (isset($payload['listenedThresholdPercent'])) {
			$this->playback->saveListenedThresholdPercent($userId, (int)$payload['listenedThresholdPercent']);
		}
		if ($trackSort !== null) {
			$this->config->setUserValue($userId, Application::APP_ID, 'default_track_sort', $trackSort);
		}
		if ($collectionSort !== null) {
			$this->config->setUserValue($userId, Application::APP_ID, 'default_collection_sort', $collectionSort);
		}
		if (array_key_exists('continuityEnabled', $payload)) {
			$this->config->setUserValue(
				$userId,
				Application::APP_ID,
				'continuity_enabled',
				self::coerceBool($payload['continuityEnabled']) ? '1' : '0',
			);
		}
		return $this->getPrefs($userId);
	}

	/**
	 * Strict boolean coercion for JSON/API clients.
	 * PHP's `(bool)"false"` is true — that must never flip an opt-in preference on.
	 */
	public static function coerceBool(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return ((int)$value) === 1;
		}
		if ($value === null) {
			return false;
		}
		if (is_string($value)) {
			$normalized = strtolower(trim($value));
			if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
				return true;
			}
			if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
				return false;
			}
			return false;
		}
		return false;
	}

	/**
	 * @param list<string> $allowlist
	 */
	private function readSort(string $userId, string $key, array $allowlist, string $default): string
	{
		$raw = trim($this->config->getUserValue($userId, Application::APP_ID, $key, ''));
		if ($raw === '') {
			return $default;
		}
		if (in_array($raw, $allowlist, true)) {
			return $raw;
		}
		// US-015-AC-4: a stale value (e.g. 'played' from an older build) must
		// not crash the app — fall back and leave one debug breadcrumb.
		$this->logger?->debug('AudioCheck: ignoring unknown stored sort preference', [
			'app' => Application::APP_ID,
			'key' => $key,
		]);
		return $default;
	}

	/**
	 * @param list<string> $allowlist
	 */
	private static function assertSortAllowed(mixed $value, array $allowlist, string $field): string
	{
		if (!is_string($value) || !in_array($value, $allowlist, true)) {
			throw new ValidationException('Invalid sort order.', 0, null, [$field => 'invalid_value']);
		}
		return $value;
	}
}
