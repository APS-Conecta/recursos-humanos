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
 * Withdraw and Cancellation (recursos-humanos#8): where a Request's Cancellation is. A Withdraw
 * and a Cancellation change the Request's state and add trail steps, so nothing else is new.
 */
class Version000100Date20261201000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$requests = $schema->getTable('rh_requests');
		if (!$requests->hasColumn('cancellation')) {
			// A CancellationState; null while nobody asked for one.
			$requests->addColumn('cancellation', Types::STRING, ['notnull' => false, 'length' => 32]);
		}

		return $schema;
	}
}
