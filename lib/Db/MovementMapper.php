<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Movement> */
class MovementMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'rh_movements', Movement::class);
	}

	/** @return list<Movement> the person's Movements, newest first */
	public function of(string $uid): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('uid', $query->createNamedParameter($uid)))
			->orderBy('effective_on', 'DESC')->addOrderBy('id', 'DESC');
		return $this->findEntities($query);
	}

	/** The id of the last Movement written; 0 before the first. */
	public function lastId(): int {
		$query = $this->db->getQueryBuilder();
		$query->select($query->func()->max('id'))->from($this->getTableName());
		$result = $query->executeQuery();
		$id = $result->fetchOne();
		$result->closeCursor();
		return (int)$id;
	}

	/** @return list<string> the people who have the Movement named $onceKey */
	public function holders(string $onceKey): array {
		$query = $this->db->getQueryBuilder();
		$query->select('uid')->from($this->getTableName())
			->where($query->expr()->eq('once_key', $query->createNamedParameter($onceKey)));
		$result = $query->executeQuery();
		$uids = [];
		while (($row = $result->fetch()) !== false) {
			$uids[] = (string)$row['uid'];
		}
		$result->closeCursor();
		return $uids;
	}

	/**
	 * @param list<string> $kinds
	 * @return list<Movement> the Movements of $kinds dated on or after $day, oldest first
	 */
	public function from(string $day, array $kinds): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->gte('effective_on', $query->createNamedParameter($day)))
			->andWhere($query->expr()->in('kind', $query->createNamedParameter($kinds, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('effective_on')->addOrderBy('id');
		return $this->findEntities($query);
	}

	/** Whether any Movement is dated in $year. */
	public function datedIn(int $year): bool {
		$query = $this->db->getQueryBuilder();
		$query->select('id')->from($this->getTableName())
			->where($query->expr()->gte('effective_on', $query->createNamedParameter("$year-01-01")))
			->andWhere($query->expr()->lte('effective_on', $query->createNamedParameter("$year-12-31")))
			->setMaxResults(1);
		$result = $query->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}
}
