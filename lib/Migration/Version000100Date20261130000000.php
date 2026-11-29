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
 * Half days and Accumulation (recursos-humanos#9): a Request's kind, and the half of the day a
 * half-day Request takes. Nothing here is ever deleted.
 */
class Version000100Date20261130000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$requests = $schema->getTable('rh_requests');
		if (!$requests->hasColumn('kind')) {
			// Days of a Leave type ('leave'), or an Accumulation of the year's Annual leave.
			$requests->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'leave']);
		}
		if (!$requests->hasColumn('half')) {
			// 'morning' or 'afternoon' for a half day; null for whole days.
			$requests->addColumn('half', Types::STRING, ['notnull' => false, 'length' => 16]);
		}

		return $schema;
	}
}
