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
 * The Year close runs (recursos-humanos#16; recursos-humanos#1, Schema): each Year close and each
 * day the lapse warnings went out, once, with when and by whom.
 */
class Version000100Date20261205000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('rh_year_close_runs')) {
			$runs = $schema->createTable('rh_year_close_runs');
			$runs->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			// close or lapseWarning.
			$runs->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			// Y-m-d: a Year close's 31 December, or the day the lapse warnings went out.
			$runs->addColumn('run_on', Types::STRING, ['notnull' => true, 'length' => 10]);
			$runs->addColumn('ran_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			// What ran it: occ, or null for the background job.
			$runs->addColumn('ran_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$runs->setPrimaryKey(['id']);
			// Two runs at the same moment cannot both write a year's close or a day's warnings.
			$runs->addUniqueIndex(['kind', 'run_on'], 'rh_year_close_runs_once');
		}

		return $schema;
	}
}
