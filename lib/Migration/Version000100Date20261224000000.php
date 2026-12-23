<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The record keeps a copy of the account's name, and the typed nombres and apellidos go. A record
 * made before takes the account's display name; one whose account is gone keeps the typed ones.
 */
class Version000100Date20261224000000 extends SimpleMigrationStep {
	/** @var array<int, string> each record's name, by id, read before its typed columns go */
	private array $names = [];

	public function __construct(
		private IDBConnection $db,
		private IUserManager $users,
	) {
	}

	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->getTable('rh_people')->hasColumn('given_names')) {
			return;
		}

		$query = $this->db->getQueryBuilder();
		$rows = $query->select('id', 'uid', 'given_names', 'surnames')->from('rh_people')->executeQuery();
		while ($row = $rows->fetch()) {
			$this->names[(int)$row['id']] = $this->users->getDisplayName((string)$row['uid']) ?? $row['given_names'] . ' ' . $row['surnames'];
		}
		$rows->closeCursor();
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$people = $schema->getTable('rh_people');
		if ($people->hasColumn('given_names')) {
			// Holds the longest kept name: 200 nombres, a space and 200 apellidos.
			$people->addColumn('name', Types::STRING, ['notnull' => false, 'length' => 401]);
			$people->dropColumn('given_names');
			$people->dropColumn('surnames');
		}

		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach ($this->names as $id => $name) {
			$query = $this->db->getQueryBuilder();
			$query->update('rh_people')
				->set('name', $query->createNamedParameter($name))
				->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
	}
}
