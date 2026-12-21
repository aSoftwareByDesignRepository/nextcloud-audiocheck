<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Exception\ValidationException;
use OCA\AudioCheck\Service\ArchiveService;
use OCA\AudioCheck\Util\CollectionIdentity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * BE-02 / UX-02 archive write path: malformed keys are rejected before any
 * SQL runs, components are decoded at write time (never accepted from the
 * client), archive/restore are idempotent, and the per-user cap holds.
 */
final class ArchiveServiceTest extends TestCase
{
	private const NOW = 1_700_000_000;

	private const KEY = 'TGlicmFyeQpCb29r'; // placeholder, real keys come from CollectionIdentity::key

	/** @var list<array<string, mixed>> */
	private array $capturedValues = [];

	/**
	 * @param list<array<string, mixed>> $fetchRows rows returned by executeQuery() in order
	 */
	private function qb(array $fetchRows = [], int $statementResult = 1, ?\Throwable $statementError = null): IQueryBuilder&MockObject
	{
		$expr = $this->createMock(IExpressionBuilder::class);
		foreach (['eq', 'neq', 'isNull', 'isNotNull', 'like', 'in'] as $method) {
			$expr->method($method)->willReturn($method);
		}
		$composite = $this->createMock(ICompositeExpression::class);
		$expr->method('andX')->willReturn($composite);
		$expr->method('orX')->willReturn($composite);
		$func = $this->createMock(IFunctionBuilder::class);
		$func->method('count')->willReturn($this->createMock(IQueryFunction::class));
		$func->method('max')->willReturn($this->createMock(IQueryFunction::class));
		$func->method('min')->willReturn($this->createMock(IQueryFunction::class));

		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnCallback(
			static function () use (&$fetchRows) {
				return array_shift($fetchRows) ?? false;
			},
		);
		$result->method('closeCursor');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('func')->willReturn($func);
		foreach ([
			'select', 'selectAlias', 'selectDistinct', 'addSelect', 'from',
			'insert', 'update', 'delete', 'set', 'setValue', 'where', 'andWhere',
			'orWhere', 'groupBy', 'addGroupBy', 'having', 'orderBy', 'addOrderBy',
			'join', 'innerJoin', 'leftJoin', 'setMaxResults', 'setFirstResult',
		] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('values')->willReturnCallback(function (array $values) use ($qb): IQueryBuilder {
			$this->capturedValues[] = $values;
			return $qb;
		});
		$qb->method('executeQuery')->willReturn($result);
		if ($statementError !== null) {
			$qb->method('executeStatement')->willThrowException($statementError);
		} else {
			$qb->method('executeStatement')->willReturn($statementResult);
		}
		// Bound values stay readable so assertions can verify WHAT is written.
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$qb->method('createFunction')->willReturnArgument(0);
		return $qb;
	}

	/** @param list<IQueryBuilder> $qbs */
	private function service(array $qbs = []): ArchiveService
	{
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnOnConsecutiveCalls(...$qbs);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		return new ArchiveService($db, $time);
	}

	private static function keyFor(string $album, string $artist = 'A. Uthor', string $kind = 'audiobook'): string
	{
		return CollectionIdentity::key($album, $artist, $kind);
	}

	public function testMalformedKeysAreRejectedBeforeAnyDbAccess(): void
	{
		$bad = [
			'not-base64-###',
			base64_encode('three-parts-missing'),
			self::keyFor('Book', 'A', 'video'),       // unknown kind
			CollectionIdentity::key('', 'A', 'music'), // empty album component
			str_repeat('a', 513),                     // over column capacity
		];
		foreach ($bad as $key) {
			$db = $this->createMock(IDBConnection::class);
			$db->expects(self::never())->method('getQueryBuilder');
			$svc = new ArchiveService($db, $this->createMock(ITimeFactory::class));
			try {
				$svc->archive('alice', $key);
				self::fail('malformed key must be rejected: ' . json_encode(substr($key, 0, 40)));
			} catch (ValidationException $e) {
				self::assertSame(['collectionKey' => 'invalid'], $e->getFields());
			}
		}
	}

	public function testArchiveWritesDecodedComponentsAndCanonicalKey(): void
	{
		$this->capturedValues = [];
		$canonical = self::keyFor('The Book', 'The Author', 'audiobook');
		$row = ['collection_key' => $canonical, 'label' => 'The Book', 'kind' => 'audiobook', 'archived_at' => self::NOW];
		$svc = $this->service([
			$this->qb([]),                 // findRow → no existing
			$this->qb([['c' => 0]]),       // countForUser
			$this->qb(),                   // insert
			$this->qb([$row]),             // findRow after insert
		]);

		$result = $svc->archive('alice', $canonical, '  The Book  ');

		self::assertFalse($result['alreadyExisted']);
		self::assertSame($canonical, $result['archived']['collectionKey']);
		self::assertSame('audiobook', $result['archived']['kind']);
		self::assertSame(self::NOW, $result['archived']['archivedAt']);

		self::assertCount(1, $this->capturedValues);
		$values = $this->capturedValues[0];
		self::assertSame('alice', $values['user_id']);
		self::assertSame($canonical, $values['collection_key']);
		self::assertSame('The Book', $values['album'], 'decoded album stored on the row');
		self::assertSame('The Author', $values['album_artist'], 'decoded album_artist stored on the row');
		self::assertSame('audiobook', $values['kind'], 'decoded kind stored on the row');
		self::assertSame('The Book', $values['label']);
		self::assertSame(self::NOW, $values['archived_at']);
	}

	public function testArchiveFallsBackToAlbumWhenLabelMissing(): void
	{
		$this->capturedValues = [];
		$canonical = self::keyFor('Folder Book');
		$svc = $this->service([
			$this->qb([]),
			$this->qb([['c' => 0]]),
			$this->qb(),
			$this->qb([['collection_key' => $canonical, 'label' => 'Folder Book', 'kind' => 'audiobook', 'archived_at' => self::NOW]]),
		]);
		$svc->archive('alice', $canonical, '   ');
		self::assertSame('Folder Book', $this->capturedValues[0]['label'], 'empty client label → album snapshot');
	}

	public function testArchiveIsIdempotent(): void
	{
		$canonical = self::keyFor('Done Book');
		$existing = ['collection_key' => $canonical, 'label' => 'Done Book', 'kind' => 'audiobook', 'archived_at' => self::NOW - 10];
		$svc = $this->service([$this->qb([$existing])]);

		$first = $svc->archive('alice', $canonical, 'Done Book');
		self::assertTrue($first['alreadyExisted']);
		self::assertSame($canonical, $first['archived']['collectionKey']);
		self::assertSame([], $this->capturedValues, 'an existing row must not be re-inserted');
	}

	public function testArchiveCapEnforced(): void
	{
		$canonical = self::keyFor('Over Cap');
		$svc = $this->service([
			$this->qb([]),                                          // findRow → none
			$this->qb([['c' => ArchiveService::MAX_ARCHIVED_PER_USER]]), // at cap
		]);
		try {
			$svc->archive('alice', $canonical, 'Over Cap');
			self::fail('the 20,000-row cap must reject the write');
		} catch (ValidationException $e) {
			self::assertSame(['collectionKey' => 'limit_reached'], $e->getFields());
		}
		self::assertSame([], $this->capturedValues, 'no insert past the cap');
	}

	public function testConcurrentArchiveLosesRaceAndReturnsExistingRow(): void
	{
		$canonical = self::keyFor('Raced Book');
		$raceLoser = $this->getMockBuilder(DBException::class)->onlyMethods(['getReason'])->getMock();
		$raceLoser->method('getReason')->willReturn(DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$existing = ['collection_key' => $canonical, 'label' => 'Raced Book', 'kind' => 'audiobook', 'archived_at' => self::NOW];
		$svc = $this->service([
			$this->qb([]),                              // findRow → none
			$this->qb([['c' => 0]]),                    // count
			$this->qb([], 0, $raceLoser),               // insert → unique violation
			$this->qb([$existing]),                     // findRow → winner's row
		]);
		$result = $svc->archive('alice', $canonical, 'Raced Book');
		self::assertTrue($result['alreadyExisted']);
		self::assertSame($canonical, $result['archived']['collectionKey']);
	}

	public function testNonUniqueDbErrorIsRethrown(): void
	{
		$canonical = self::keyFor('Err Book');
		$error = $this->getMockBuilder(DBException::class)->onlyMethods(['getReason'])->getMock();
		$error->method('getReason')->willReturn(DBException::REASON_DEADLOCK);
		$svc = $this->service([
			$this->qb([]),
			$this->qb([['c' => 0]]),
			$this->qb([], 0, $error),
		]);
		$this->expectException(DBException::class);
		$svc->archive('alice', $canonical, 'Err Book');
	}

	public function testRestoreDeletesCanonicallyAndReports(): void
	{
		$canonical = self::keyFor('Done Book');
		// A padded/variant encoding of the same triple restores the same row.
		$variant = $canonical . (strlen($canonical) % 4 !== 0 ? str_repeat('=', 4 - (strlen($canonical) % 4)) : '');
		$svc = $this->service([
			$this->qb([], 1),  // DELETE affected 1 row
			$this->qb([], 0),  // second call → nothing left
		]);
		self::assertTrue($svc->restore('alice', $variant));
		self::assertFalse($svc->restore('alice', $variant), 'restore is idempotent');
	}

	public function testRestoreRejectsMalformedKey(): void
	{
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::never())->method('getQueryBuilder');
		$svc = new ArchiveService($db, $this->createMock(ITimeFactory::class));
		$this->expectException(ValidationException::class);
		$svc->restore('alice', '###');
	}

	public function testListArchivedFormatsRowsNewestFirst(): void
	{
		$rows = [
			['collection_key' => self::keyFor('B2'), 'label' => 'B2', 'kind' => 'audiobook', 'archived_at' => 200],
			['collection_key' => self::keyFor('B1'), 'label' => 'B1', 'kind' => 'audiobook', 'archived_at' => 100],
		];
		$svc = $this->service([$this->qb($rows)]);
		$list = $svc->listArchived('alice', 'audiobook');
		self::assertCount(2, $list);
		self::assertSame('B2', $list[0]['label']);
		self::assertSame('audiobook', $list[0]['kind']);
		self::assertSame(200, $list[0]['archivedAt']);
	}

	public function testPurgeUserDeletesAllRows(): void
	{
		$qb = $this->qb([], 3);
		$qb->expects(self::once())->method('delete')->with('ac_archived_collections')->willReturnSelf();
		$svc = $this->service([$qb]);
		$svc->purgeUser('ghost');
	}
}
