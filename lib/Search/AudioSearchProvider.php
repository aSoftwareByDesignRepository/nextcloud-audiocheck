<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Search;

use OCA\AudioCheck\AppInfo\Application;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\AppIconService;
use OCA\AudioCheck\Service\LibraryService;
use OCA\AudioCheck\Service\PlaylistService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/**
 * IN-02 / BE-04: AudioCheck in Nextcloud's unified search.
 *
 * Every row comes from a service that already scopes by the requesting user
 * (LibraryService / PlaylistService), so a search can never reveal another
 * user's library. Archived collections are excluded by the listing default
 * (BE-02). Empty sections are simply not returned.
 */
class AudioSearchProvider implements IProvider
{
	private const SECTION_LIMIT = 5;

	public function __construct(
		private LibraryService $library,
		private PlaylistService $playlists,
		private AccessControlService $access,
		private AppIconService $icons,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
	) {
	}

	public function getId(): string
	{
		return Application::APP_ID;
	}

	public function getName(): string
	{
		// Product name, never translated (LC-09).
		return 'AudioCheck';
	}

	public function getOrder(string $route, array $routeParameters): ?int
	{
		return 50;
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult
	{
		$uid = $user->getUID();
		$term = trim($query->getTerm());
		if ($term === '' || !$this->access->canUseApp($uid)) {
			return SearchResult::complete($this->getName(), []);
		}

		$icon = $this->icons->surfaceIconPath();
		$thumbnail = $icon !== '' ? $this->urlGenerator->getAbsoluteURL($icon) : '';

		$entries = [];
		foreach ($this->searchTracks($uid, $term, $thumbnail) as $entry) {
			$entries[] = $entry;
		}
		foreach ($this->searchCollections($uid, $term, $thumbnail) as $entry) {
			$entries[] = $entry;
		}
		foreach ($this->searchPlaylists($uid, $term, $thumbnail) as $entry) {
			$entries[] = $entry;
		}

		return SearchResult::complete($this->getName(), $entries);
	}

	/** @return list<SearchResultEntry> */
	private function searchTracks(string $uid, string $term, string $thumbnail): array
	{
		$result = $this->library->listTracks($uid, null, $term, LibraryService::SORT_TITLE, 1, self::SECTION_LIMIT);
		$entries = [];
		foreach ($result['items'] as $track) {
			if (count($entries) >= self::SECTION_LIMIT) {
				break;
			}
			// Inaccessible files are redacted by LibraryService (empty title);
			// listing them would be a dead end, so they are not returned.
			if (!empty($track['unavailable']) || trim((string)($track['title'] ?? '')) === '') {
				continue;
			}
			$subline = implode(' · ', array_filter([
				trim((string)($track['artist'] ?? '')),
				trim((string)($track['album'] ?? '')),
			], static fn(string $part): bool => $part !== ''));
			if ($subline === '') {
				// No new l10n strings: the file name explains the match.
				$subline = trim((string)($track['fileName'] ?? ''));
			}
			$entries[] = new SearchResultEntry(
				$thumbnail,
				(string)$track['title'],
				$subline,
				$this->urlGenerator->linkToRouteAbsolute('audiocheck.page.index', ['fileId' => (int)$track['fileId']]),
			);
		}
		return $entries;
	}

	/** @return list<SearchResultEntry> */
	private function searchCollections(string $uid, string $term, string $thumbnail): array
	{
		$result = $this->library->listCollections($uid, null, $term, LibraryService::SORT_TITLE, 1, self::SECTION_LIMIT);
		$entries = [];
		foreach ($result['items'] as $collection) {
			$title = trim((string)($collection['title'] ?? ''));
			if ($title === '') {
				continue;
			}
			$subtitle = trim((string)($collection['subtitle'] ?? ''));
			if ($subtitle === '') {
				$subtitle = ($collection['kind'] ?? '') === 'audiobook' ? $this->l10n->t('Audiobooks') : $this->l10n->t('Music');
			}
			$entries[] = new SearchResultEntry(
				$thumbnail,
				$title,
				$subtitle,
				// The browse page filters through the in-app search query.
				$this->urlGenerator->linkToRouteAbsolute('audiocheck.page.browse', ['q' => $title]),
			);
		}
		return $entries;
	}

	/** @return list<SearchResultEntry> */
	private function searchPlaylists(string $uid, string $term, string $thumbnail): array
	{
		$needle = mb_strtolower($term);
		$entries = [];
		foreach ($this->playlists->listPlaylists($uid) as $playlist) {
			if (count($entries) >= self::SECTION_LIMIT) {
				break;
			}
			$name = trim((string)($playlist['name'] ?? ''));
			if ($name === '' || !str_contains(mb_strtolower($name), $needle)) {
				continue;
			}
			$entries[] = new SearchResultEntry(
				$thumbnail,
				$name,
				$this->l10n->t('Playlist'),
				$this->urlGenerator->linkToRouteAbsolute('audiocheck.page.playlist', ['id' => (int)$playlist['id']]),
			);
		}
		return $entries;
	}
}
