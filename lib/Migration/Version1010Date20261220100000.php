<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Archived collections (SPEC BE-01 / §23):
 *  - ac_archived_collections — one row per user + collection_key marking a
 *    collection as archived so listings can exclude it. `album` /
 *    `album_artist` store the decoded key components because the base64url
 *    key cannot be re-derived portably in SQL (decision
 *    20261220-archive-filter-key-components).
 */
class Version1010Date20261220100000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('ac_archived_collections')) {
			$t = $schema->createTable('ac_archived_collections');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('collection_key', Types::STRING, ['length' => 512, 'notnull' => true]);
			$t->addColumn('kind', Types::STRING, ['length' => 16, 'notnull' => true]);
			$t->addColumn('label', Types::STRING, ['length' => 255, 'notnull' => true]);
			$t->addColumn('archived_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('album', Types::STRING, ['length' => 512, 'notnull' => false]);
			$t->addColumn('album_artist', Types::STRING, ['length' => 512, 'notnull' => false]);
			$t->setPrimaryKey(['id'], 'ac_arch_pk');
			$t->addUniqueIndex(['user_id', 'collection_key'], 'ac_arch_user_key_uq');
			$t->addIndex(['user_id', 'kind'], 'ac_arch_user_kind_idx');
		}

		return $schema;
	}
}
