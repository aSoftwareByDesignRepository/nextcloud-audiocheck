<?php

declare(strict_types=1);

namespace OCA\AudioCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Continuity sync + bookmarks (SPEC BE-01 / §23 IN-01, §24 UX-03):
 *  - ac_continuity_progress — per-user listen progress keyed by content
 *    fingerprint (local tracks have no file_id).
 *  - ac_continuity_playlists — client-owned playlists with tombstones
 *    (deleted_at) for last-writer-wins merge.
 *  - ac_continuity_playlist_items — ordered items; order is the identity,
 *    duplicate fingerprints are allowed.
 *  - ac_bookmarks — server-track rows carry file_id, local-track rows carry
 *    fingerprint; exactly one is set (service-enforced).
 */
class Version1011Date20261220110000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('ac_continuity_progress')) {
			$t = $schema->createTable('ac_continuity_progress');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('fingerprint', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('position_ms', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('duration_ms', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('playback_speed', Types::INTEGER, ['notnull' => true, 'default' => 100]);
			$t->addColumn('finished', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('client_updated_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('server_updated_at', Types::BIGINT, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'ac_cont_prog_pk');
			$t->addUniqueIndex(['user_id', 'fingerprint'], 'ac_cont_prog_user_fp_uq');
		}

		if (!$schema->hasTable('ac_continuity_playlists')) {
			$t = $schema->createTable('ac_continuity_playlists');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('client_uuid', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('name', Types::STRING, ['length' => 255, 'notnull' => true]);
			$t->addColumn('sort_mode', Types::STRING, ['length' => 16, 'notnull' => true, 'default' => 'manual']);
			$t->addColumn('client_created_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('client_updated_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('server_updated_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('deleted_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'ac_cont_pl_pk');
			$t->addUniqueIndex(['user_id', 'client_uuid'], 'ac_cont_pl_user_uuid_uq');
		}

		if (!$schema->hasTable('ac_continuity_playlist_items')) {
			$t = $schema->createTable('ac_continuity_playlist_items');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('playlist_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('fingerprint', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('sort_order', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id'], 'ac_cont_pli_pk');
			$t->addUniqueIndex(['playlist_id', 'sort_order'], 'ac_cont_pli_pl_order_uq');
			$t->addIndex(['playlist_id', 'sort_order'], 'ac_cont_pli_pl_idx');
		}

		if (!$schema->hasTable('ac_bookmarks')) {
			$t = $schema->createTable('ac_bookmarks');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('client_uuid', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('fingerprint', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('position_ms', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('note', Types::STRING, ['length' => 1000, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('deleted_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'ac_bm_pk');
			$t->addUniqueIndex(['user_id', 'client_uuid'], 'ac_bm_user_uuid_uq');
			$t->addIndex(['user_id', 'file_id', 'position_ms'], 'ac_bm_user_file_pos_idx');
			$t->addIndex(['user_id', 'fingerprint', 'position_ms'], 'ac_bm_user_fp_pos_idx');
			$t->addIndex(['user_id', 'deleted_at'], 'ac_bm_user_deleted_idx');
		}

		return $schema;
	}
}
