<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Search;

use OCA\AudioCheck\Search\AudioSearchProvider;
use OCA\AudioCheck\Service\AccessControlService;
use OCA\AudioCheck\Service\AppIconService;
use OCA\AudioCheck\Service\LibraryService;
use OCA\AudioCheck\Service\PlaylistService;
use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\ISearchQuery;
use PHPUnit\Framework\TestCase;

/**
 * IN-02 / BE-04: unified-search provider contract.
 *
 * Service scoping itself is covered by LibraryScopeIntegrationTest; this test
 * pins the provider's own rules: access gate, per-section limits, deep links,
 * archival default, empty sections dropped and the uid forwarded everywhere.
 */
final class AudioSearchProviderTest extends TestCase
{
	private LibraryService $library;
	private PlaylistService $playlists;
	private AccessControlService $access;
	private IURLGenerator $urlGenerator;
	private AudioSearchProvider $provider;

	protected function setUp(): void
	{
		$this->library = $this->createMock(LibraryService::class);
		$this->playlists = $this->createMock(PlaylistService::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->method('getAbsoluteURL')->willReturnCallback(
			static fn(string $path): string => 'https://cloud.example' . $path,
		);
		$this->urlGenerator->method('imagePath')->willReturn('/apps/audiocheck/img/app-dashboard.svg');
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			static fn(string $route, array $params = []): string => 'https://cloud.example/'
				. $route . ($params === [] ? '' : '?' . http_build_query($params)),
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn(string $text): string => $text);
		$icons = new AppIconService($this->urlGenerator, $this->createMock(IAppManager::class));

		$this->provider = new AudioSearchProvider(
			$this->library,
			$this->playlists,
			$this->access,
			$icons,
			$this->urlGenerator,
			$l10n,
		);
	}

	private function user(string $uid = 'alice'): IUser
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	private function query(string $term = 'son'): ISearchQuery
	{
		$query = $this->createMock(ISearchQuery::class);
		$query->method('getTerm')->willReturn($term);
		return $query;
	}

	/** @return list<array<string, mixed>> */
	private function entries(\OCP\Search\SearchResult $result): array
	{
		return array_map(
			static fn(object $entry): array => $entry->jsonSerialize(),
			$result->jsonSerialize()['entries'],
		);
	}

	public function testIdentityIsTheAppIdWithAStableOrder(): void
	{
		self::assertSame('audiocheck', $this->provider->getId());
		self::assertSame('AudioCheck', $this->provider->getName());
		self::assertSame(50, $this->provider->getOrder('audiocheck.page.index', []));
	}

	public function testEmptyTermReturnsNothingWithoutTouchingServices(): void
	{
		$this->access->expects(self::never())->method('canUseApp');
		$this->library->expects(self::never())->method('listTracks');
		$this->playlists->expects(self::never())->method('listPlaylists');

		self::assertSame([], $this->entries($this->provider->search($this->user(), $this->query('   '))));
	}

	public function testRestrictedUserGetsNoEntriesAndNoLibraryRead(): void
	{
		$this->access->expects(self::once())->method('canUseApp')->with('alice')->willReturn(false);
		$this->library->expects(self::never())->method('listTracks');
		$this->library->expects(self::never())->method('listCollections');
		$this->playlists->expects(self::never())->method('listPlaylists');

		self::assertSame([], $this->entries($this->provider->search($this->user(), $this->query())));
	}

	public function testTracksAreLimitedToFiveAndDeepLinkToThePlayer(): void
	{
		$items = [];
		for ($i = 1; $i <= 7; $i++) {
			$items[] = [
				'fileId' => 100 + $i,
				'title' => 'Song ' . $i,
				'artist' => 'Artist',
				'album' => 'Album',
				'unavailable' => false,
			];
		}
		// An unavailable track is redacted by LibraryService and must not surface.
		$items[] = ['fileId' => 999, 'title' => '', 'artist' => '', 'album' => '', 'unavailable' => true];
		$this->access->method('canUseApp')->willReturn(true);
		$this->library->expects(self::once())->method('listTracks')
			->with('alice', null, 'son', LibraryService::SORT_TITLE, 1, 5)
			->willReturn(['items' => $items, 'total' => 8, 'page' => 1, 'limit' => 5]);
		$this->library->method('listCollections')->willReturn(['items' => [], 'total' => 0, 'page' => 1, 'limit' => 5]);
		$this->playlists->method('listPlaylists')->willReturn([]);

		$entries = $this->entries($this->provider->search($this->user(), $this->query()));
		self::assertCount(5, $entries, 'listTracks already limits; the extra redacted row is dropped');
		self::assertSame('Song 1', $entries[0]['title']);
		self::assertSame('Artist · Album', $entries[0]['subline']);
		self::assertStringContainsString('fileId=101', $entries[0]['resourceUrl']);
		self::assertSame('https://cloud.example/apps/audiocheck/img/app-dashboard.svg', $entries[0]['thumbnailUrl']);
	}

	public function testCollectionsDeepLinkIntoBrowseSearch(): void
	{
		$this->access->method('canUseApp')->willReturn(true);
		$this->library->method('listTracks')->willReturn(['items' => [], 'total' => 0, 'page' => 1, 'limit' => 5]);
		$this->library->expects(self::once())->method('listCollections')
			->with('alice', null, 'son', LibraryService::SORT_TITLE, 1, 5)
			->willReturn([
				'items' => [[
					'key' => 'k1',
					'title' => 'Songs of the North',
					'subtitle' => 'The Artist',
					'kind' => 'audiobook',
					'trackCount' => 3,
				]],
				'total' => 1,
				'page' => 1,
				'limit' => 5,
			]);
		$this->playlists->method('listPlaylists')->willReturn([]);

		$entries = $this->entries($this->provider->search($this->user(), $this->query()));
		self::assertCount(1, $entries);
		self::assertSame('Songs of the North', $entries[0]['title']);
		self::assertSame('The Artist', $entries[0]['subline']);
		self::assertStringContainsString('audiocheck.page.browse', $entries[0]['resourceUrl']);
		self::assertStringContainsString('q=Songs', $entries[0]['resourceUrl']);
	}

	public function testPlaylistsAreFilteredAndCapped(): void
	{
		$this->access->method('canUseApp')->willReturn(true);
		$this->library->method('listTracks')->willReturn(['items' => [], 'total' => 0, 'page' => 1, 'limit' => 5]);
		$this->library->method('listCollections')->willReturn(['items' => [], 'total' => 0, 'page' => 1, 'limit' => 5]);
		$rows = [
			['id' => 1, 'name' => 'Sonata'],
			['id' => 2, 'name' => 'Workout'],
			['id' => 3, 'name' => 'Seasonal'],
			['id' => 4, 'name' => 'Songs'],
			['id' => 5, 'name' => 'Songbird'],
			['id' => 6, 'name' => 'Sonnet'],
			['id' => 7, 'name' => 'Podcast'],
		];
		$this->playlists->expects(self::once())->method('listPlaylists')->with('alice')->willReturn($rows);

		$entries = $this->entries($this->provider->search($this->user(), $this->query('SON')));
		self::assertCount(5, $entries);
		self::assertSame('Sonata', $entries[0]['title']);
		self::assertSame('Playlist', $entries[0]['subline']);
		self::assertStringContainsString('id=1', $entries[0]['resourceUrl']);
	}

	public function testEmptySectionsAreNotReturned(): void
	{
		$this->access->method('canUseApp')->willReturn(true);
		$this->library->method('listTracks')->willReturn(['items' => [], 'total' => 0, 'page' => 1, 'limit' => 5]);
		$this->library->method('listCollections')->willReturn(['items' => [], 'total' => 0, 'page' => 1, 'limit' => 5]);
		$this->playlists->method('listPlaylists')->willReturn([]);

		self::assertSame([], $this->entries($this->provider->search($this->user(), $this->query())));
	}
}
