<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @template-extends QBMapper<Holiday> */
class HolidayMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'rh_holidays', Holiday::class);
	}

	/** @return list<Holiday> the year's holidays in the list, by day */
	public function ofYear(int $year): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->gte('active_on', $query->createNamedParameter("$year-01-01")))
			->andWhere($query->expr()->lte('active_on', $query->createNamedParameter("$year-12-31")))
			->orderBy('active_on');
		return $this->findEntities($query);
	}

	/** The holiday while it is in the list, its row locked until the transaction ends when $lock. */
	public function active(int $id, bool $lock = false): ?Holiday {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id)))
			->andWhere($query->expr()->isNotNull('active_on'));
		if ($lock) {
			$query->forUpdate();
		}
		try {
			return $this->findEntity($query);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
