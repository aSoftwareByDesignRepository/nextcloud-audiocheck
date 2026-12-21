<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Integration;

use OCA\AudioCheck\Service\FileAccessService;
use OCA\AudioCheck\Service\PlaylistService;
use OCA\AudioCheck\Tests\Shim\IntegrationTestUsers;
use Test\TestCase;

/** BE-19 / RI-06: the same file may appear more than once in a playlist. */
final class PlaylistDuplicatesIntegrationTest extends TestCase
{
	private const OWNER = 'ac_pl_dup';
	private const PASSWORD = 'ac-test-pass-9xK!';

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker with NEXTCLOUD_ROOT).');
		}
		IntegrationTestUsers::remove(self::OWNER);
	}

	protected function tearDown(): void
	{
		IntegrationTestUsers::clearSession();
		IntegrationTestUsers::remove(self::OWNER);
	}

	public function testSameFileCanBeAddedTwiceAndSurvivesReorder(): void
	{
		IntegrationTestUsers::create(self::OWNER, self::PASSWORD);

		/** @var FileAccessService $access */
		$access = \OC::$server->get(FileAccessService::class);
		$file = $access->getUserFolder(self::OWNER)->newFile('dup.mp3');
		$file->putContent($this->minimalMp3Bytes());
		$fileId = (int)$file->getId();

		/** @var PlaylistService $playlists */
		$playlists = \OC::$server->get(PlaylistService::class);
		$playlist = $playlists->createPlaylist(self::OWNER, 'Duplicates');

		$playlists->addItem(self::OWNER, (int)$playlist['id'], $fileId);
		$playlists->addItem(self::OWNER, (int)$playlist['id'], $fileId);

		$full = $playlists->getPlaylist(self::OWNER, (int)$playlist['id']);
		$this->assertCount(2, $full['items'], 'duplicate add must produce two rows');
		$ids = array_map(static fn (array $i): int => (int)$i['id'], $full['items']);
		$this->assertNotSame($ids[0], $ids[1], 'each duplicate row has its own item id');
		foreach ($full['items'] as $item) {
			$this->assertSame($fileId, (int)$item['fileId']);
		}

		// Reorder is a permutation over row ids — duplicates swap cleanly.
		$playlists->reorderItems(self::OWNER, (int)$playlist['id'], [$ids[1], $ids[0]]);
		$after = $playlists->getPlaylist(self::OWNER, (int)$playlist['id']);
		$this->assertSame([$ids[1], $ids[0]], array_map(static fn (array $i): int => (int)$i['id'], $after['items']));
	}

	private function minimalMp3Bytes(): string
	{
		return "ID3\x03\x00\x00\x00\x00\x00\x00"
			. "\xFF\xFB\x90\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";
	}
}
