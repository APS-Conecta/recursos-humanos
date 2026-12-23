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

/** The sent mark of each Reminder, one per Request and kind (recursos-humanos#121). */
class Version000100Date20261224000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('rh_reminders')) {
			$reminders = $schema->createTable('rh_reminders');
			$reminders->addColumn('request_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$reminders->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$reminders->setPrimaryKey(['request_id', 'kind'], 'rh_reminders_pk');
		}
		return $schema;
	}
}
