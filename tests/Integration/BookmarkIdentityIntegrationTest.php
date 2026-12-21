<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Integration;

use OCA\AudioCheck\Exception\NotFoundException;
use OCA\AudioCheck\Service\BookmarkService;
use OCA\AudioCheck\Tests\Shim\IntegrationTestUsers;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * SPEC §34.5 A-05: rows with both or neither of file_id/fingerprint are
 * skipped on read (debug log) and removed by repairInvalidIdentities() —
 * never silently merged. Matrix fix wave BE-15/A-05.
 */
final class BookmarkIdentityIntegrationTest extends TestCase
{
	private const USER = 'ac_bm_ident';
	private const PASSWORD = 'ac-test-pass-9xK!';

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker with NEXTCLOUD_ROOT).');
		}
		IntegrationTestUsers::remove(self::USER);
		$this->purgeRows();
	}

	protected function tearDown(): void
	{
		IntegrationTestUsers::clearSession();
		$this->purgeRows();
		IntegrationTestUsers::remove(self::USER);
	}

	private function db(): IDBConnection
	{
		return \OC::$server->get(IDBConnection::class);
	}

	private function service(): BookmarkService
	{
		return \OC::$server->get(BookmarkService::class);
	}

	private function purgeRows(): void
	{
		if (!isset(\OC::$server)) {
			return;
		}
		$qb = $this->db()->getQueryBuilder();
		$qb->delete('ac_bookmarks')->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::USER)));
		$qb->executeStatement();
	}

	/**
	 * Insert a bookmark row bypassing service validation (legacy/corrupt
	 * fixture). Exactly the shapes the A-05 repair job must catch.
	 */
	private function insertRawRow(?int $fileId, ?string $fingerprint, string $uuid, ?int $deletedAt = null): int
	{
		$now = time();
		$qb = $this->db()->getQueryBuilder();
		$qb->insert('ac_bookmarks')
			->values([
				'user_id' => $qb->createNamedParameter(self::USER),
				'client_uuid' => $qb->createNamedParameter($uuid),
				'file_id' => $qb->createNamedParameter($fileId, $fileId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
				'fingerprint' => $qb->createNamedParameter($fingerprint, $fingerprint === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
				'position_ms' => $qb->createNamedParameter(1000, \PDO::PARAM_INT),
				'note' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
				'created_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, \PDO::PARAM_INT),
				'deleted_at' => $qb->createNamedParameter($deletedAt, $deletedAt === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
			]);
		$qb->executeStatement();
		return (int)$qb->getLastInsertId();
	}

	private function rowExists(int $id): bool
	{
		$qb = $this->db()->getQueryBuilder();
		$qb->select('id')
			->from('ac_bookmarks')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$exists = $result->fetch() !== false;
		$result->closeCursor();
		return $exists;
	}

	public function testInvalidIdentityRowsAreSkippedOnRead(): void
	{
		IntegrationTestUsers::create(self::USER, self::PASSWORD);
		$svc = $this->service();
		$fp = str_repeat('b', 64);

		$both = $this->insertRawRow(123, $fp, 'bad-both');
		$neither = $this->insertRawRow(null, null, 'bad-neither');
		$valid = $this->insertRawRow(null, $fp, 'good-fp');

		$list = $svc->listBookmarks(self::USER);
		$ids = array_column($list, 'id');
		self::assertContains($valid, $ids);
		self::assertNotContains($both, $ids, 'both-identity row must be skipped');
		self::assertNotContains($neither, $ids, 'neither-identity row must be skipped');

		// Addressed routes collapse invalid rows to the same not-found.
		foreach ([$both, $neither] as $badId) {
			try {
				$svc->updateBookmark(self::USER, $badId, 5, 'x');
				self::fail('Expected NotFoundException for invalid-identity row');
			} catch (NotFoundException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testRepairDeletesOnlyInvalidRows(): void
	{
		IntegrationTestUsers::create(self::USER, self::PASSWORD);
		$svc = $this->service();
		$fp = str_repeat('c', 64);

		$both = $this->insertRawRow(123, $fp, 'fix-both');
		$neither = $this->insertRawRow(null, null, 'fix-neither');
		// A tombstoned invalid row is still invalid — repaired all the same.
		$bothDeleted = $this->insertRawRow(123, $fp, 'fix-both-del', time());
		$valid = $this->insertRawRow(null, $fp, 'fix-good');

		$removed = $svc->repairInvalidIdentities();
		self::assertSame(3, $removed);
		self::assertFalse($this->rowExists($both));
		self::assertFalse($this->rowExists($neither));
		self::assertFalse($this->rowExists($bothDeleted));
		self::assertTrue($this->rowExists($valid), 'valid rows must survive repair');
	}

	public function testRepairIsBoundedByLimit(): void
	{
		IntegrationTestUsers::create(self::USER, self::PASSWORD);
		$svc = $this->service();

		$this->insertRawRow(null, null, 'lim-1');
		$this->insertRawRow(null, null, 'lim-2');
		$this->insertRawRow(null, null, 'lim-3');

		$removed = $svc->repairInvalidIdentities(2);
		self::assertSame(2, $removed, 'repair batch must be bounded');
		self::assertSame(1, $svc->repairInvalidIdentities(2), 'second batch removes the remainder');
	}
}
