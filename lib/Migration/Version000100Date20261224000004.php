<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Each Request's written signature, null on a Request made without one (recursos-humanos#115). */
class Version000100Date20261224000004 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$requests = $schema->getTable('rh_requests');
		foreach (['given_names', 'surnames'] as $column) {
			if (!$requests->hasColumn($column)) {
				$requests->addColumn($column, Types::STRING, ['notnull' => false, 'length' => 200]);
			}
		}
		return $schema;
	}
}
