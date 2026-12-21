<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Playlist duplicates alignment (SPEC BE-19 / RI-06):
 *  - drops ac_pli_pl_file_uq so the same file can appear more than once in a
 *    playlist. Item identity is the row id (reorder is a permutation over row
 *    ids), so duplicates are preserved end to end: API add, import, export.
 */
class Version1013Date20261221120000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('ac_playlist_items')) {
			$t = $schema->getTable('ac_playlist_items');
			if ($t->hasIndex('ac_pli_pl_file_uq')) {
				$t->dropIndex('ac_pli_pl_file_uq');
			}
		}

		return $schema;
	}
}
