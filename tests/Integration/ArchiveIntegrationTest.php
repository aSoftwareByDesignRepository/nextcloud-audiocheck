<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Integration;

use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\ArchiveService;
use OCA\AudioCheck\Service\FileAccessService;
use OCA\AudioCheck\Service\LibraryService;
use OCA\AudioCheck\Service\PlaylistService;
use OCA\AudioCheck\Service\PlayQueueService;
use OCA\AudioCheck\Service\ScanService;
use OCA\AudioCheck\Tests\Shim\IntegrationTestUsers;
use OCA\AudioCheck\Util\CollectionIdentity;
use OCP\Files\File;
use Test\TestCase;

/**
 * UX-02 / BE-02 archive round-trip on a real database:
 * - archived collections are hidden from collections/tracks/ids/facets by
 *   default, `archived=only` returns exactly the archived roster (AC-4),
 *   `archived=include` shows both;
 * - a rescan adding files to an archived collection keeps it archived (AC-8);
 * - archive/restore are idempotent; a second user's data is untouched (AC-7);
 * - purgeUser removes every row (BE-11 erasure hook).
 */
final class ArchiveIntegrationTest extends TestCase
{
	private const USER_A = 'ac_arch_it_a';
	private const USER_B = 'ac_arch_it_b';
	private const PASSWORD = 'ac-arch-it-9xK!';

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker with NEXTCLOUD_ROOT).');
		}
		// A crashed/aborted run leaves archive rows behind — tearDown only purges
		// on normal exit, so setUp must clean too (`archived=only` asserts an
		// exact roster and stale leftovers break it).
		$this->purgeArchiveRows(self::USER_A);
		$this->purgeArchiveRows(self::USER_B);
		IntegrationTestUsers::remove(self::USER_A, self::USER_B);
	}

	protected function tearDown(): void
	{
		$this->purgeArchiveRows(self::USER_A);
		$this->purgeArchiveRows(self::USER_B);
		IntegrationTestUsers::clearSession();
		IntegrationTestUsers::remove(self::USER_A, self::USER_B);
		if (class_exists(\OC_Util::class)) {
			\OC_Util::tearDownFS();
		}
		parent::tearDown();
	}

	private function purgeArchiveRows(string $userId): void
	{
		try {
			$this->archiveService()->purgeUser($userId);
		} catch (\Throwable) {
		}
	}

	private function archiveService(): ArchiveService
	{
		return new ArchiveService(
			\OC::$server->get(\OCP\IDBConnection::class),
			\OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class),
		);
	}

	/**
	 * One folder-grouped audiobook library; every file in the folder forms a
	 * single collection (group_by_folder).
	 *
	 * @param list<string> $fileNames
	 * @return array{key:string,fileIds:list<int>}
	 */
	private function seedCollection(string $userId, string $folderName, array $fileNames): array
	{
		$user = IntegrationTestUsers::create($userId, self::PASSWORD);
		IntegrationTestUsers::loginAs($user);

		/** @var FileAccessService $access */
		$access = \OC::$server->get(FileAccessService::class);
		$home = $access->getUserFolder($userId);
		$libFolder = $home->newFolder($folderName);
		$fileIds = [];
		foreach ($fileNames as $name) {
			/** @var File $file */
			$file = $libFolder->newFile($name);
			$file->putContent($this->minimalMp3Bytes());
			$fileIds[] = (int)$file->getId();
		}

		/** @var LibraryService $libraries */
		$libraries = \OC::$server->get(LibraryService::class);
		$added = $libraries->addLibrary($userId, null, true, LibraryService::KIND_AUDIOBOOK, '/' . $folderName);
		$libraries->updateLibrary($userId, (int)$added['library']['id'], null, null, true);

		/** @var ScanService $scan */
		$scan = \OC::$server->get(ScanService::class);
		foreach ($libFolder->getDirectoryListing() as $node) {
			if ($node instanceof File) {
				$scan->handleNodeEvent($userId, $node, 'written');
			}
		}

		$collections = $libraries->listCollections($userId, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50);
		self::assertCount(1, $collections['items'], 'fixture must form exactly one collection');
		return ['key' => (string)$collections['items'][0]['key'], 'fileIds' => $fileIds];
	}

	private function collectionKeys(LibraryService $library, string $userId, string $archived = 'exclude'): array
	{
		$result = $library->listCollections($userId, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50, $archived);
		return array_map(static fn (array $c): string => (string)$c['key'], $result['items']);
	}

	public function testArchiveHidesCollectionAndRestoreBringsItBackExactlyOnce(): void
	{
		$fixture = $this->seedCollection(self::USER_A, 'ArchLib', ['t1.mp3', 't2.mp3']);
		$key = $fixture['key'];
		$archive = $this->archiveService();
		/** @var LibraryService $library */
		$library = \OC::$server->get(LibraryService::class);

		$result = $archive->archive(self::USER_A, $key, 'Done book');
		self::assertFalse($result['alreadyExisted']);
		self::assertSame($key, $result['archived']['collectionKey']);
		self::assertSame('audiobook', $result['archived']['kind']);
		self::assertSame('Done book', $result['archived']['label']);

		// Idempotent create (UX-02-AC-2).
		$again = $archive->archive(self::USER_A, $key, 'Done book');
		self::assertTrue($again['alreadyExisted']);
		self::assertCount(1, $archive->listArchived(self::USER_A));
		self::assertCount(1, $archive->listArchived(self::USER_A, 'audiobook'));
		self::assertSame([], $archive->listArchived(self::USER_A, 'music'));

		// Hidden from every default listing surface.
		self::assertSame([], $this->collectionKeys($library, self::USER_A), 'archived collection must leave the default list');
		self::assertSame(0, $library->listTracks(self::USER_A, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50)['total'], 'archived tracks hidden');
		self::assertSame([], $library->listTrackFileIds(self::USER_A, 'audiobook', null)['fileIds'], 'archived ids hidden');
		$facets = $library->listFacets(self::USER_A, 'folders', null, 'audiobook', 1, 0);
		foreach ($facets['items'] as $item) {
			self::assertStringNotContainsString('ArchLib', (string)$item['name'], 'archived tracks must not feed facets');
		}

		// archived=only: the roster is exactly the archive rows (UX-02-AC-4).
		self::assertSame([$key], $this->collectionKeys($library, self::USER_A, 'only'));
		$onlyTracks = $library->listTracks(self::USER_A, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50, false, null, null, null, null, null, false, 'only');
		sort($fixture['fileIds']);
		$onlyIds = array_map(static fn (array $t): int => (int)$t['fileId'], $onlyTracks['items']);
		sort($onlyIds);
		self::assertSame($fixture['fileIds'], $onlyIds, 'archived=only tracks == archived roster');
		$onlyFileIds = $library->listTrackFileIds(self::USER_A, 'audiobook', null, false, null, null, null, null, null, false, 'only');
		sort($onlyFileIds['fileIds']);
		self::assertSame($fixture['fileIds'], $onlyFileIds['fileIds']);

		// archived=include: archived + non-archived both appear.
		self::assertSame([$key], $this->collectionKeys($library, self::USER_A, 'include'));

		// Restore: exactly once, idempotent afterwards.
		self::assertTrue($archive->restore(self::USER_A, $key));
		self::assertFalse($archive->restore(self::USER_A, $key));
		self::assertSame([], $archive->listArchived(self::USER_A));
		self::assertSame([$key], $this->collectionKeys($library, self::USER_A), 'restored collection returns in its normal position');
	}

	public function testInvalidArchivedParamIsRejected(): void
	{
		$this->seedCollection(self::USER_A, 'ArchLib', ['t1.mp3']);
		/** @var LibraryService $library */
		$library = \OC::$server->get(LibraryService::class);
		$this->expectException(ValidationException::class);
		$library->listCollections(self::USER_A, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50, 'everything');
	}

	public function testRescanKeepsCollectionArchived(): void
	{
		// UX-02-AC-8: new files joining the archived collection do not unhide it.
		$fixture = $this->seedCollection(self::USER_A, 'ArchLib', ['t1.mp3']);
		$key = $fixture['key'];
		$archive = $this->archiveService();
		$archive->archive(self::USER_A, $key, 'Book');

		/** @var FileAccessService $access */
		$access = \OC::$server->get(FileAccessService::class);
		$folder = $access->getUserFolder(self::USER_A)->get('ArchLib');
		/** @var File $extra */
		$extra = $folder->newFile('t2-later.mp3');
		$extra->putContent($this->minimalMp3Bytes());
		/** @var ScanService $scan */
		$scan = \OC::$server->get(ScanService::class);
		$scan->handleNodeEvent(self::USER_A, $extra, 'written');

		/** @var LibraryService $library */
		$library = \OC::$server->get(LibraryService::class);
		self::assertSame([], $this->collectionKeys($library, self::USER_A), 'the collection stays archived after rescan');
		self::assertSame([$key], $this->collectionKeys($library, self::USER_A, 'only'));
		$tracks = $library->listTracks(self::USER_A, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50);
		foreach ($tracks['items'] as $track) {
			self::assertNotSame((int)$extra->getId(), (int)$track['fileId'], 'new track in archived collection stays hidden');
		}
	}

	public function testSecondUserNeverSeesArchiveRowsOrEffects(): void
	{
		// UX-02-AC-7: identical folder names produce identical keys; only the
		// owner's row may exist or filter anything.
		$a = $this->seedCollection(self::USER_A, 'ArchLib', ['t1.mp3']);
		$b = $this->seedCollection(self::USER_B, 'ArchLib', ['t1.mp3']);
		self::assertSame($a['key'], $b['key'], 'same folder structure → same collection key (scoping is by user_id)');

		$archive = $this->archiveService();
		$archive->archive(self::USER_A, $a['key'], 'A book');

		/** @var LibraryService $library */
		$library = \OC::$server->get(LibraryService::class);
		self::assertSame([], $archive->listArchived(self::USER_B), 'B has no archive rows');
		self::assertSame([$b['key']], $this->collectionKeys($library, self::USER_B), 'B keeps its collection');
		self::assertSame([], $this->collectionKeys($library, self::USER_B, 'only'), 'B sees no archived-only rows');
		self::assertNotSame(
			[],
			$library->listTracks(self::USER_B, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50)['items'],
			"B's tracks are unaffected by A's archive",
		);
	}

	public function testArchiveLeavesPlaylistItemsAndQueueUnchanged(): void
	{
		// UX-02-AC-3 (server half): archive is a visibility flag only — the
		// collection's files keep their playlist entries and queue rows.
		$fixture = $this->seedCollection(self::USER_A, 'ArchLib', ['t1.mp3', 't2.mp3']);
		[$fileA, $fileB] = $fixture['fileIds'];

		/** @var PlaylistService $playlists */
		$playlists = \OC::$server->get(PlaylistService::class);
		$playlist = $playlists->createPlaylist(self::USER_A, 'Road trip');
		$playlist = $playlists->addItem(self::USER_A, (int)$playlist['id'], $fileA);
		$itemId = (int)$playlist['items'][0]['id'];

		/** @var PlayQueueService $queue */
		$queue = \OC::$server->get(PlayQueueService::class);
		$queue->saveQueue(self::USER_A, [$fileA, $fileB], 0, 100, false, 'off');

		$archive = $this->archiveService();
		$archive->archive(self::USER_A, $fixture['key'], 'Book');

		$items = $playlists->getPlaylist(self::USER_A, (int)$playlist['id'])['items'];
		self::assertCount(1, $items, 'playlist entry survives archiving its collection');
		self::assertSame($itemId, (int)$items[0]['id']);
		self::assertCount(2, $queue->getQueue(self::USER_A)['items'], 'queue rows survive archiving');

		$archive->restore(self::USER_A, $fixture['key']);
		self::assertCount(1, $playlists->getPlaylist(self::USER_A, (int)$playlist['id'])['items'], 'restore leaves the playlist intact');
		self::assertCount(2, $queue->getQueue(self::USER_A)['items'], 'restore leaves the queue intact');

		// Cleanup so the shared queue/playlist tables stay empty for other tests.
		$queue->clearQueue(self::USER_A);
		$playlists->deletePlaylist(self::USER_A, (int)$playlist['id']);
	}

	public function testPurgeUserRemovesArchiveRows(): void
	{
		$fixture = $this->seedCollection(self::USER_A, 'ArchLib', ['t1.mp3']);
		$archive = $this->archiveService();
		$archive->archive(self::USER_A, $fixture['key'], 'Book');
		self::assertSame(1, $archive->countForUser(self::USER_A));

		$archive->purgeUser(self::USER_A);
		self::assertSame(0, $archive->countForUser(self::USER_A));
		self::assertSame([], $archive->listArchived(self::USER_A));

		/** @var LibraryService $library */
		$library = \OC::$server->get(LibraryService::class);
		self::assertSame([$fixture['key']], $this->collectionKeys($library, self::USER_A), 'purged archive → collection visible again');
	}

	public function testMalformedKeyRejectedOnArchiveAndRestore(): void
	{
		$archive = $this->archiveService();
		foreach (['archive', 'restore'] as $op) {
			try {
				if ($op === 'archive') {
					$archive->archive(self::USER_A, '###', 'x');
				} else {
					$archive->restore(self::USER_A, '###');
				}
				self::fail("$op must reject a malformed key");
			} catch (ValidationException $e) {
				self::assertSame('invalid', $e->getFields()['collectionKey'] ?? '', $op);
			}
		}
	}

	private function minimalMp3Bytes(): string
	{
		return "ID3\x03\x00\x00\x00\x00\x00\x00"
			. "\xFF\xFB\x90\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";
	}
}
