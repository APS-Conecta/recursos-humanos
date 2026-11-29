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
 * Registration (recursos-humanos#7): a Request's Receipt folio and the days HR adjusted, the days
 * a trail step set, the Request a Movement came from, and the folio counter. Nothing here is ever
 * deleted.
 */
class Version000100Date20261129000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$requests = $schema->getTable('rh_requests');
		if (!$requests->hasColumn('adjusted_days')) {
			// The days HR set for shift staff before registering; null keeps the app's count.
			$requests->addColumn('adjusted_days', Types::DECIMAL, ['notnull' => false, 'precision' => 8, 'scale' => 2]);
		}
		if (!$requests->hasColumn('folio')) {
			$requests->addColumn('folio', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		}

		$steps = $schema->getTable('rh_request_steps');
		if (!$steps->hasColumn('days')) {
			// The days an adjustment set; null for any other step.
			$steps->addColumn('days', Types::DECIMAL, ['notnull' => false, 'precision' => 8, 'scale' => 2]);
		}

		$movements = $schema->getTable('rh_movements');
		if (!$movements->hasColumn('request_id')) {
			// The Request a use came from; null for a grant.
			$movements->addColumn('request_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		}

		// One row per Receipt folio: its id is the folio, so two registrations at the same moment
		// never take the same one.
		if (!$schema->hasTable('rh_folios')) {
			$folios = $schema->createTable('rh_folios');
			$folios->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$folios->addColumn('request_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$folios->setPrimaryKey(['id']);
			$folios->addUniqueIndex(['request_id'], 'rh_folios_request');
		}

		return $schema;
	}
}
