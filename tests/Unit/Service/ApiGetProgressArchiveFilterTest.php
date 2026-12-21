<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Service\FileAccessService;
use OCA\AudioCheck\Service\PlaybackStateService;
use OCA\AudioCheck\Util\CollectionIdentity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * BE-02 behavioral test (matrix: ApiGetProgressArchiveFilterTest): the
 * Continue-listening query backing GET /api/progress must exclude archived
 * collections via the decoded-identity LEFT JOIN + IS NULL — an archived book
 * can never resurface there.
 */
final class ApiGetProgressArchiveFilterTest extends TestCase
{
	/** @var list<array{0:string,1:string,2:string,3:list<mixed>}> */
	private array $joins = [];

	/** @var list<mixed> */
	private array $whereParts = [];

	/** @var list<list<mixed>> args of every andX() call (join conditions land here) */
	private array $compositeArgs = [];

	private function service(): PlaybackStateService
	{
		$this->joins = [];
		$this->whereParts = [];
		$this->compositeArgs = [];

		$expr = $this->createMock(IExpressionBuilder::class);
		foreach (['eq', 'neq', 'gt'] as $method) {
			$expr->method($method)->willReturnCallback(
				static fn (...$args): string => $method . '(' . implode(',', array_map('strval', $args)) . ')',
			);
		}
		$composite = $this->createMock(ICompositeExpression::class);
		$expr->method('andX')->willReturnCallback(function (...$args) use ($composite): ICompositeExpression {
			$this->compositeArgs[] = $args;
			return $composite;
		});
		$expr->method('orX')->willReturnCallback(function (...$args) use ($composite): ICompositeExpression {
			$this->compositeArgs[] = $args;
			return $composite;
		});
		$expr->method('isNull')->willReturnCallback(static fn ($x): string => 'isNull(' . $x . ')');
		$expr->method('isNotNull')->willReturnCallback(static fn ($x): string => 'isNotNull(' . $x . ')');

		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn(false);
		$result->method('closeCursor');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		foreach (['select', 'from', 'where', 'orderBy', 'setMaxResults'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('leftJoin')->willReturnCallback(
			function (string $fromAlias, string $join, string $alias, $condition = null) use ($qb): IQueryBuilder {
				$this->joins[] = [$fromAlias, $join, $alias, $this->compositeArgs];
				return $qb;
			},
		);
		$qb->method('andWhere')->willReturnCallback(
			function (...$predicates) use ($qb): IQueryBuilder {
				foreach ($predicates as $p) {
					$this->whereParts[] = $p;
				}
				return $qb;
			},
		);
		$qb->method('createNamedParameter')->willReturnCallback(static fn ($v): string => ':' . (is_scalar($v) ? (string)$v : 'p'));
		$qb->method('createFunction')->willReturnArgument(0);
		$qb->method('executeQuery')->willReturn($result);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return new PlaybackStateService(
			$db,
			$this->createMock(FileAccessService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IConfig::class),
		);
	}

	public function testContinueListeningJoinsArchiveTableAndFiltersOnNull(): void
	{
		$svc = $this->service();
		$svc->getContinueListening('alice');

		$archiveJoin = null;
		foreach ($this->joins as [$fromAlias, $join, $alias, $conditionArgs]) {
			if ($join === 'ac_archived_collections') {
				$archiveJoin = [$fromAlias, $join, $alias, $conditionArgs];
			}
		}
		self::assertNotNull($archiveJoin, 'getContinueListening must LEFT JOIN ac_archived_collections');
		[$fromAlias, , $alias, $conditionArgs] = $archiveJoin;
		self::assertSame('t', $fromAlias);
		self::assertSame('ac_arch', $alias);
		$condText = json_encode($conditionArgs);
		foreach (['ac_arch.album', 'ac_arch.album_artist', 'ac_arch.kind', 'ac_arch.user_id'] as $needle) {
			self::assertStringContainsString($needle, (string)$condText, 'join condition must match the decoded ' . $needle);
		}
		self::assertContains('isNull(ac_arch.id)', $this->whereParts, 'archived rows are excluded');

		// The library join resolving the effective kind must exist (LEFT —
		// unindexed play_state rows still surface).
		$libJoin = array_filter($this->joins, static fn ($j): bool => $j[1] === 'ac_libraries');
		self::assertNotEmpty($libJoin, 'ac_libraries must be joined for the effective kind expression');
	}

	public function testGetProgressWithoutFileIdUsesTheFilteredContinueList(): void
	{
		$svc = $this->service();
		$result = $svc->getProgress('alice', null);
		self::assertArrayHasKey('continue', $result);
		self::assertContains('isNull(ac_arch.id)', $this->whereParts);
	}
}
