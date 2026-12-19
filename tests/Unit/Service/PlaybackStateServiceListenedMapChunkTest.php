<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Tests\Unit\Service;

use OCA\AudioCheck\Service\FileAccessService;
use OCA\AudioCheck\Service\PlaybackStateService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * One IN() with every file id of a big folder crosses the >1000 expression
 * list limit (hard error on Oracle, logged by core on MySQL). getListenedMap
 * must chunk internally so no caller can trip it.
 */
final class PlaybackStateServiceListenedMapChunkTest extends TestCase
{
	public function testListenedMapChunksLargeFolderBelowTheListLimit(): void
	{
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq');
		$expr->method('in')->willReturn('in');

		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn(false);
		$result->method('closeCursor');

		$chunkSizes = [];
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('executeQuery')->willReturn($result);
		$qb->method('createNamedParameter')->willReturnCallback(
			static function ($value, $type = null) use (&$chunkSizes) {
				if (is_array($value)) {
					$chunkSizes[] = count($value);
					return $value;
				}
				return ':p';
			},
		);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		$svc = new PlaybackStateService(
			$db,
			$this->createMock(FileAccessService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IConfig::class),
		);

		$map = $svc->getListenedMap('user1', range(1, 1001));

		$this->assertSame([], $map);
		$this->assertSame([500, 500, 1], $chunkSizes);
		$this->assertLessThanOrEqual(1000, max($chunkSizes));
	}

	public function testListenedMapMergesRowsAcrossChunks(): void
	{
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq');
		$expr->method('in')->willReturn('in');

		$rows = [['file_id' => 1, 'listened' => 1], ['file_id' => 2, 'listened' => 0]];
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnCallback(static function () use (&$rows) {
			return array_shift($rows) ?? false;
		});
		$result->method('closeCursor');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('executeQuery')->willReturn($result);
		$qb->method('createNamedParameter')->willReturnArgument(0);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		$svc = new PlaybackStateService(
			$db,
			$this->createMock(FileAccessService::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IConfig::class),
		);

		$this->assertSame([1 => true, 2 => false], $svc->getListenedMap('user1', [1, 2, 2, -3, 0]));
	}
}
