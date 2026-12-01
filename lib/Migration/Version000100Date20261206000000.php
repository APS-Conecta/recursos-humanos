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
 * The Recount offers (recursos-humanos#47; ADR 0002): each Recount a Rule version loaded after its
 * date offers HR, with the versions it covers, its earliest date, and how HR settled it.
 */
class Version000100Date20261206000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('rh_recount_offers')) {
			$offers = $schema->createTable('rh_recount_offers');
			$offers->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			// Y-m-d: the earliest date of the Rule versions it covers.
			$offers->addColumn('starts_on', Types::STRING, ['notnull' => true, 'length' => 10]);
			// JSON: each Rule version it covers, with when it was loaded.
			$offers->addColumn('versions', Types::TEXT, ['notnull' => true]);
			// open, confirmed or dismissed.
			$offers->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16]);
			$offers->addColumn('reason', Types::TEXT, ['notnull' => false]);
			$offers->addColumn('settled_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$offers->addColumn('settled_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$offers->setPrimaryKey(['id']);
			$offers->addIndex(['state'], 'rh_recount_offers_state');
		}
		return $schema;
	}
}
