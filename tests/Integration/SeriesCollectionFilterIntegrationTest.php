<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Integration;

use OCA\AudioCheck\Service\FileAccessService;
use OCA\AudioCheck\Service\LibraryService;
use OCA\AudioCheck\Tests\Shim\IntegrationTestUsers;
use OCP\Files\File;
use Test\TestCase;

/**
 * BE-18: `series` filter on listCollections — only collections containing
 * tracks tagged with that series are returned, with counts limited to the
 * matching tracks.
 */
final class SeriesCollectionFilterIntegrationTest extends TestCase
{
	private const USER = 'ac_series_it';
	private const PASSWORD = 'ac-series-it-9xK!';

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker with NEXTCLOUD_ROOT).');
		}
		IntegrationTestUsers::remove(self::USER);
	}

	protected function tearDown(): void
	{
		$this->purgeFixtureRows();
		IntegrationTestUsers::clearSession();
		IntegrationTestUsers::remove(self::USER);
		parent::tearDown();
	}

	private function db(): \OCP\IDBConnection
	{
		return \OC::$server->get(\OCP\IDBConnection::class);
	}

	public function testSeriesFilterNarrowsCollections(): void
	{
		$uid = $this->createUser();
		$libraryId = $this->createLibrary($uid);

		$this->seedTrack($uid, $libraryId, 'wok-1.mp3', 'Ch One', 'The Way of Kings', 'Stormlight Archive');
		$this->seedTrack($uid, $libraryId, 'wok-2.mp3', 'Ch Two', 'The Way of Kings', 'Stormlight Archive');
		$this->seedTrack($uid, $libraryId, 'wor-1.mp3', 'Ch One', 'Words of Radiance', 'Stormlight Archive');
		$this->seedTrack($uid, $libraryId, 'gg-1.mp3', 'Ch One', 'Guards! Guards!', 'Discworld');
		$this->seedTrack($uid, $libraryId, 'loose.mp3', 'Ch One', 'Loose', null);

		/** @var LibraryService $library */
		$library = \OC::$server->get(LibraryService::class);

		$all = $library->listCollections($uid, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50);
		$this->assertSame(4, $all['total']);

		$stormlight = $library->listCollections($uid, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50, \OCA\AudioCheck\Util\CollectionIdentity::ARCHIVED_EXCLUDE, 'Stormlight Archive');
		$this->assertSame(2, $stormlight['total']);
		$titles = array_map(static fn (array $c): string => $c['title'], $stormlight['items']);
		sort($titles);
		$this->assertSame(['The Way of Kings', 'Words of Radiance'], $titles);
		$counts = array_column($stormlight['items'], 'trackCount', 'title');
		$this->assertSame(2, $counts['The Way of Kings']);
		$this->assertSame(1, $counts['Words of Radiance']);

		$discworld = $library->listCollections($uid, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50, \OCA\AudioCheck\Util\CollectionIdentity::ARCHIVED_EXCLUDE, 'Discworld');
		$this->assertSame(1, $discworld['total']);

		$none = $library->listCollections($uid, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50, \OCA\AudioCheck\Util\CollectionIdentity::ARCHIVED_EXCLUDE, 'No Such Series');
		$this->assertSame(0, $none['total']);

		// RI-03-AC-3: an archived book drops out of the series list and count
		// by default; archived=include still sees it.
		$wok = array_values(array_filter($stormlight['items'], static fn (array $c): bool => $c['title'] === 'The Way of Kings'))[0];
		/** @var \OCA\AudioCheck\Service\ArchiveService $archive */
		$archive = \OC::$server->get(\OCA\AudioCheck\Service\ArchiveService::class);
		$archive->archive($uid, $wok['key']);

		$after = $library->listCollections($uid, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50, \OCA\AudioCheck\Util\CollectionIdentity::ARCHIVED_EXCLUDE, 'Stormlight Archive');
		$this->assertSame(1, $after['total'], 'archived book must leave the series count');
		$this->assertSame('Words of Radiance', $after['items'][0]['title']);

		$incl = $library->listCollections($uid, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50, \OCA\AudioCheck\Util\CollectionIdentity::ARCHIVED_INCLUDE, 'Stormlight Archive');
		$this->assertSame(2, $incl['total'], 'archived=include still lists the archived book');
		$archive->purgeUser($uid);
	}

	public function testSeriesCountAndBookOrder(): void
	{
		// RI-03-AC-1 (server half): a series' books are enumerable as an exact
		// count via `series=`, and its tracks list in book order (SORT_TRACK).
		$uid = $this->createUser();
		$libraryId = $this->createLibrary($uid);
		for ($i = 1; $i <= 8; $i++) {
			$this->seedTrack($uid, $libraryId, "bp-{$i}.mp3", "Part {$i}", "Bridgerton Book {$i}", 'Bridgerton', 1, $i);
		}
		$this->seedTrack($uid, $libraryId, 'other.mp3', 'Other', 'Elsewhere', 'Other Series');

		/** @var LibraryService $library */
		$library = \OC::$server->get(LibraryService::class);
		$series = $library->listCollections($uid, 'audiobook', null, LibraryService::SORT_TITLE, 1, 50, \OCA\AudioCheck\Util\CollectionIdentity::ARCHIVED_EXCLUDE, 'Bridgerton');
		$this->assertSame(8, $series['total'], 'series filter returns all 8 books of the series');

		$tracks = $library->listTracks($uid, 'audiobook', null, LibraryService::SORT_TRACK, 1, 50, false, null, null, null, 'Bridgerton');
		$this->assertCount(8, $tracks['items']);
		$this->assertSame(
			range(1, 8),
			array_map(static fn (array $t): int => (int)$t['trackNo'], $tracks['items']),
			'series detail lists tracks in book order (track_no asc)',
		);
	}

	private function createUser(): string
	{
		IntegrationTestUsers::create(self::USER, self::PASSWORD);
		// Re-created users keep a stale FS mount cache otherwise.
		\OC_Util::tearDownFS();
		\OC_Util::setupFS(self::USER);
		return self::USER;
	}

	private function createLibrary(string $userId): int
	{
		$db = $this->db();
		$qb = $db->getQueryBuilder();
		$qb->insert('ac_libraries')
			->values([
				'user_id' => $qb->createNamedParameter($userId),
				'folder_path' => $qb->createNamedParameter('/SeriesLib'),
				'include_subfolders' => $qb->createNamedParameter(1, \PDO::PARAM_INT),
				'content_kind' => $qb->createNamedParameter('audiobook'),
				'enabled' => $qb->createNamedParameter(1, \PDO::PARAM_INT),
				'created_at' => $qb->createNamedParameter(time(), \PDO::PARAM_INT),
				'group_by_folder' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
			]);
		$qb->executeStatement();
		return (int)$qb->getLastInsertId();
	}

	private function seedTrack(string $userId, int $libraryId, string $name, string $title, string $album, ?string $series, ?int $discNo = null, ?int $trackNo = null): int
	{
		/** @var FileAccessService $access */
		$access = \OC::$server->get(FileAccessService::class);
		$folder = $access->getUserFolder($userId);
		if ($folder->nodeExists($name)) {
			$folder->get($name)->delete();
		}
		/** @var File $file */
		$file = $folder->newFile($name);
		$file->putContent($this->minimalMp3Bytes());
		$fileId = (int)$file->getId();

		$db = $this->db();
		$now = time();
		$qb = $db->getQueryBuilder();
		$metaValues = [
			'file_id' => $qb->createNamedParameter($fileId, \PDO::PARAM_INT),
			'etag' => $qb->createNamedParameter('seriestest' . $fileId),
			'mimetype' => $qb->createNamedParameter('audio/mpeg'),
			'kind' => $qb->createNamedParameter('audiobook'),
			'title' => $qb->createNamedParameter($title),
			'album' => $qb->createNamedParameter($album),
			'album_artist' => $qb->createNamedParameter('Test Narrator'),
			'duration_ms' => $qb->createNamedParameter(180000, \PDO::PARAM_INT),
			'bitrate' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
			'has_chapters' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
			'cover_state' => $qb->createNamedParameter('none'),
			'analyzed_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
		];
		if ($series !== null) {
			$metaValues['series'] = $qb->createNamedParameter($series);
		}
		if ($discNo !== null) {
			$metaValues['disc_no'] = $qb->createNamedParameter($discNo, \PDO::PARAM_INT);
		}
		if ($trackNo !== null) {
			$metaValues['track_no'] = $qb->createNamedParameter($trackNo, \PDO::PARAM_INT);
		}
		$qb->insert('ac_file_meta')->values($metaValues);
		$qb->executeStatement();
		$metaId = (int)$qb->getLastInsertId();

		$qb = $db->getQueryBuilder();
		$qb->insert('ac_tracks')
			->values([
				'user_id' => $qb->createNamedParameter($userId),
				'file_id' => $qb->createNamedParameter($fileId, \PDO::PARAM_INT),
				'meta_id' => $qb->createNamedParameter($metaId, \PDO::PARAM_INT),
				'library_id' => $qb->createNamedParameter($libraryId, \PDO::PARAM_INT),
				'rel_path' => $qb->createNamedParameter('/' . $name),
				'file_name' => $qb->createNamedParameter($name),
				'file_name_norm' => $qb->createNamedParameter(strtolower($name)),
				'mtime' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
				'size' => $qb->createNamedParameter(64, \PDO::PARAM_INT),
				'etag' => $qb->createNamedParameter($file->getEtag()),
				'added_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
				'last_seen_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
			]);
		$qb->executeStatement();

		return $fileId;
	}

	private function purgeFixtureRows(): void
	{
		if (!isset(\OC::$server)) {
			return;
		}
		$db = $this->db();
		foreach (['ac_tracks', 'ac_file_meta', 'ac_libraries'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table);
			if ($table === 'ac_file_meta') {
				$qb->where($qb->expr()->like('etag', $qb->createNamedParameter('seriestest%')));
			} else {
				$qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::USER)));
			}
			$qb->executeStatement();
		}
	}

	private function minimalMp3Bytes(): string
	{
		return "ID3\x03\x00\x00\x00\x00\x00\x00"
			. "\xFF\xFB\x90\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";
	}
}
