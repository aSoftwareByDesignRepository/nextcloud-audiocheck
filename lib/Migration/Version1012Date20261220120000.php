<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Playlist sharing (SPEC BE-01 / §23 IN-04):
 *  - ac_playlist_shares — user/group share principals per playlist;
 *    permission 1 = read, 2 = edit.
 */
class Version1012Date20261220120000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('ac_playlist_shares')) {
			$t = $schema->createTable('ac_playlist_shares');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('playlist_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('share_type', Types::STRING, ['length' => 8, 'notnull' => true]);
			$t->addColumn('share_with', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('permission', Types::INTEGER, ['notnull' => true, 'default' => 1]);
			$t->addColumn('shared_by', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'ac_share_pk');
			$t->addUniqueIndex(['playlist_id', 'share_type', 'share_with'], 'ac_share_pl_principal_uq');
			$t->addIndex(['share_with', 'share_type'], 'ac_share_recipient_idx');
		}

		return $schema;
	}
}
