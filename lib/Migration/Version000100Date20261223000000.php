<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** The account keys the person record (ADR 0007): the RUT and its unique index go. */
class Version000100Date20261223000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$people = $schema->getTable('rh_people');
		if ($people->hasColumn('rut')) {
			$people->dropIndex('rh_people_rut');
			$people->dropColumn('rut');
		}

		return $schema;
	}
}
