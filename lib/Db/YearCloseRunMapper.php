<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @template-extends QBMapper<YearCloseRun> */
class YearCloseRunMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'rh_year_close_runs', YearCloseRun::class);
	}

	/** The latest year a Year close closed; null before the first. */
	public function lastClosed(): ?int {
		$query = $this->db->getQueryBuilder();
		$query->select($query->func()->max('run_on'))->from($this->getTableName())
			->where($query->expr()->eq('kind', $query->createNamedParameter(YearCloseRun::CLOSE)));
		$result = $query->executeQuery();
		$day = $result->fetchOne();
		$result->closeCursor();
		return is_string($day) ? (int)substr($day, 0, 4) : null;
	}
}
