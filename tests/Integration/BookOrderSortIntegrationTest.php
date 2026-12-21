<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Integration;

use OCA\AudioCheck\Service\FileAccessService;
use OCA\AudioCheck\Service\LibraryService;
use OCA\AudioCheck\Tests\Shim\IntegrationTestUsers;
use OCP\Files\File;
use Test\TestCase;

/**
 * BE-16 book order (sort=track): disc_no, track_no (nulls last within a disc),
 * natural(title|file_name), file_id tiebreak — verified end to end through
 * listTracks and listTrackFileIds against real DB rows.
 */
final class BookOrderSortIntegrationTest extends TestCase
{
	private const USER = 'ac_sort_it';
	private const PASSWORD = 'ac-sort-it-9xK!';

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

	public function testBookOrderSortsDiscThenTrackThenNaturalName(): void
	{
		$uid = $this->createUser();
		$libraryId = $this->createLibrary($uid);

		$expect = [
			$this->seedTrack($uid, $libraryId, 'c1.mp3', 'Ch One', 1, 1),
			$this->seedTrack($uid, $libraryId, 'c2.mp3', 'Ch Two', 1, 2),
			$this->seedTrack($uid, $libraryId, 'c10.mp3', 'Ch Ten', 1, 10),
			// Same disc, no track number: nulls last, title first ('AAA').
			$this->seedTrack($uid, $libraryId, 'zzz.mp3', 'AAA', 1, null),
			// Natural file_name fallback: part2 before part10.
			$this->seedTrack($uid, $libraryId, 'part10.mp3', '', 1, null),
			$this->seedTrack($uid, $libraryId, 'part2.mp3', '', 1, null),
			$this->seedTrack($uid, $libraryId, 'd2c1.mp3', 'D2 Ch One', 2, 1),
		];
		$expectedOrder = [$expect[0], $expect[1], $expect[2], $expect[3], $expect[5], $expect[4], $expect[6]];

		/** @var LibraryService $library */
		$library = \OC::$server->get(LibraryService::class);
		$result = $library->listTracks($uid, null, null, LibraryService::SORT_TRACK, 1, 50);
		self::assertSame(7, $result['total']);
		self::assertSame(
			$expectedOrder,
			array_map(static fn (array $t): int => (int)$t['fileId'], $result['items']),
			'sort=track must yield disc/track/natural-name order',
		);

		$ids = $library->listTrackFileIds($uid, null, null, false, null, null, null, null, null, false, 'exclude', LibraryService::SORT_TRACK);
		self::assertSame($expectedOrder, $ids['fileIds'], 'listTrackFileIds must apply the same book order');

		// Page 2 of a 5-per-page listing continues the same global order.
		$page2 = $library->listTracks($uid, null, null, LibraryService::SORT_TRACK, 2, 5);
		self::assertSame([$expect[4], $expect[6]], array_map(static fn (array $t): int => (int)$t['fileId'], $page2['items']));
	}

	public function testOtherSortsStillUseSqlPagination(): void
	{
		$uid = $this->createUser();
		$libraryId = $this->createLibrary($uid);
		$this->seedTrack($uid, $libraryId, 'b.mp3', 'Bravo', 1, 1);
		$this->seedTrack($uid, $libraryId, 'a.mp3', 'Alpha', 1, 2);

		/** @var LibraryService $library */
		$library = \OC::$server->get(LibraryService::class);
		$result = $library->listTracks($uid, null, null, LibraryService::SORT_TITLE, 1, 1);
		self::assertSame(2, $result['total']);
		self::assertCount(1, $result['items']);
		self::assertSame('Alpha', $result['items'][0]['title']);
	}

	private function createUser(): string
	{
		$user = IntegrationTestUsers::create(self::USER, self::PASSWORD);
		IntegrationTestUsers::loginAs($user);
		// The uid is deleted+recreated between tests; the stale mount must go
		// or getUserFolder() resolves the removed home directory.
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
				'folder_path' => $qb->createNamedParameter('/SortLib'),
				'include_subfolders' => $qb->createNamedParameter(1, \PDO::PARAM_INT),
				'content_kind' => $qb->createNamedParameter('audiobook'),
				'enabled' => $qb->createNamedParameter(1, \PDO::PARAM_INT),
				'created_at' => $qb->createNamedParameter(time(), \PDO::PARAM_INT),
				'group_by_folder' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
			]);
		$qb->executeStatement();
		return (int)$qb->getLastInsertId();
	}

	private function seedTrack(string $userId, int $libraryId, string $name, string $title, ?int $discNo, ?int $trackNo): int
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
			'etag' => $qb->createNamedParameter('sorttest' . $fileId),
			'mimetype' => $qb->createNamedParameter('audio/mpeg'),
			'kind' => $qb->createNamedParameter('audiobook'),
			'title' => $qb->createNamedParameter($title),
			'duration_ms' => $qb->createNamedParameter(180000, \PDO::PARAM_INT),
			'bitrate' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
			'has_chapters' => $qb->createNamedParameter(0, \PDO::PARAM_INT),
			'cover_state' => $qb->createNamedParameter('none'),
			'analyzed_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
		];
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
		foreach (['ac_tracks', 'ac_libraries'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::USER)));
			try {
				$qb->executeStatement();
			} catch (\Throwable) {
			}
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('ac_file_meta')->where($qb->expr()->like('etag', $qb->createNamedParameter('sorttest%')));
		try {
			$qb->executeStatement();
		} catch (\Throwable) {
		}
	}

	private function minimalMp3Bytes(): string
	{
		return "ID3\x04\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00", 16);
	}
}
