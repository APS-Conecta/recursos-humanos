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
 * Deciders (recursos-humanos#13): the Stand-ins HR names, whom a trail step's Stand-in stood in
 * for, and the outside document a Director's Request is registered with. Nothing here is ever
 * deleted.
 */
class Version000100Date20261203000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('rh_stand_ins')) {
			$standIns = $schema->createTable('rh_stand_ins');
			$standIns->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$standIns->addColumn('jefatura', Types::STRING, ['notnull' => true, 'length' => 64]);
			$standIns->addColumn('stand_in', Types::STRING, ['notnull' => true, 'length' => 64]);
			// Y-m-d, both included.
			$standIns->addColumn('starts_on', Types::STRING, ['notnull' => true, 'length' => 10]);
			$standIns->addColumn('ends_on', Types::STRING, ['notnull' => true, 'length' => 10]);
			$standIns->addColumn('set_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$standIns->addColumn('set_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$standIns->setPrimaryKey(['id']);
			$standIns->addIndex(['jefatura'], 'rh_stand_ins_jefatura');
			$standIns->addIndex(['stand_in'], 'rh_stand_ins_stand_in');
		}

		$steps = $schema->getTable('rh_request_steps');
		if (!$steps->hasColumn('stands_in_for')) {
			// The Jefatura a Stand-in decided for; null for any other step.
			$steps->addColumn('stands_in_for', Types::STRING, ['notnull' => false, 'length' => 64]);
		}

		$requests = $schema->getTable('rh_requests');
		if (!$requests->hasColumn('document_number')) {
			// The outside document a Director's Request is registered with; null for any other.
			$requests->addColumn('document_number', Types::STRING, ['notnull' => false, 'length' => 64]);
			$requests->addColumn('document_date', Types::STRING, ['notnull' => false, 'length' => 10]);
		}

		return $schema;
	}
}
