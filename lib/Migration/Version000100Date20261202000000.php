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
 * The other Legal leave types, on-behalf entry and late Requests (recursos-humanos#10): a
 * bereavement's relationship, who entered a Request for someone else, and the «Ingresada después»
 * mark. Nothing here is ever deleted.
 */
class Version000100Date20261202000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$requests = $schema->getTable('rh_requests');
		if (!$requests->hasColumn('relationship')) {
			// A Relationship for a bereavement; null for every other Leave type.
			$requests->addColumn('relationship', Types::STRING, ['notnull' => false, 'length' => 32]);
		}
		if (!$requests->hasColumn('entered_by')) {
			// The uid of the HR officer or Jefatura who entered it for the person; null when the person asked.
			$requests->addColumn('entered_by', Types::STRING, ['notnull' => false, 'length' => 64]);
		}
		if (!$requests->hasColumn('late')) {
			// «Ingresada después»: its first day had passed when it was asked.
			$requests->addColumn('late', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}

		return $schema;
	}
}
