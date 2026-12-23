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

/** What the app last wrote as each person's Out-of-office (recursos-humanos#123). */
class Version000100Date20261224000003 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('rh_out_of_office')) {
			$written = $schema->createTable('rh_out_of_office');
			$written->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$written->addColumn('first_day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$written->addColumn('last_day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$written->addColumn('replacement', Types::STRING, ['notnull' => false, 'length' => 64]);
			$written->setPrimaryKey(['uid'], 'rh_out_of_office_pk');
		}
		return $schema;
	}
}
