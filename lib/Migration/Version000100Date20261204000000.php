<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Public holidays (recursos-humanos#17): the days the holiday refresh adds from the online list
 * and the regional and local ones HR adds; the national list the app ships stays in its seed
 * files. A removed day keeps its row, with who removed it and when.
 */
class Version000100Date20261204000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('rh_holidays')) {
			$holidays = $schema->createTable('rh_holidays');
			$holidays->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			// Y-m-d.
			$holidays->addColumn('holiday_on', Types::STRING, ['notnull' => true, 'length' => 10]);
			// The day while the holiday is in the list, null once removed: the unique index lets
			// the list hold each day once, however many removed rows share it.
			$holidays->addColumn('active_on', Types::STRING, ['notnull' => false, 'length' => 10]);
			$holidays->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 100]);
			// national, regional or local.
			$holidays->addColumn('scope', Types::STRING, ['notnull' => true, 'length' => 16]);
			// online or hr; the shipped list is the seed files'.
			$holidays->addColumn('source', Types::STRING, ['notnull' => true, 'length' => 16]);
			// The HR officer who added it; null for the holiday refresh.
			$holidays->addColumn('added_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$holidays->addColumn('added_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$holidays->addColumn('removed_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$holidays->addColumn('removed_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$holidays->setPrimaryKey(['id']);
			$holidays->addIndex(['holiday_on'], 'rh_holidays_on');
			$holidays->addUniqueIndex(['active_on'], 'rh_holidays_active_on');
		}

		return $schema;
	}
}
