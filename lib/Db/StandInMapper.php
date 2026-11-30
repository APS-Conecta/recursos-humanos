<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @template-extends QBMapper<StandIn> */
class StandInMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'rh_stand_ins', StandIn::class);
	}

	/** The Stand-in of the Jefatura on $day: the latest named whose range covers it. */
	public function on(string $jefatura, string $day): ?StandIn {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('jefatura', $query->createNamedParameter($jefatura)))
			->andWhere($query->expr()->lte('starts_on', $query->createNamedParameter($day)))
			->andWhere($query->expr()->gte('ends_on', $query->createNamedParameter($day)))
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($query);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** Whether the account stands in for some Jefatura on $day. */
	public function standsInOn(string $uid, string $day): bool {
		return $this->jefaturasOn($uid, $day) !== [];
	}

	/** @return list<string> the Jefaturas the account stands in for on $day */
	public function jefaturasOn(string $uid, string $day): array {
		$query = $this->db->getQueryBuilder();
		$query->select('jefatura')->from($this->getTableName())
			->where($query->expr()->eq('stand_in', $query->createNamedParameter($uid)))
			->andWhere($query->expr()->lte('starts_on', $query->createNamedParameter($day)))
			->andWhere($query->expr()->gte('ends_on', $query->createNamedParameter($day)));
		$jefaturas = [];
		foreach ($this->findEntities($query) as $standIn) {
			if ($this->on($standIn->getJefatura(), $day)?->getStandIn() === $uid) {
				$jefaturas[] = $standIn->getJefatura();
			}
		}
		return array_values(array_unique($jefaturas));
	}

	/** @return list<StandIn> the Jefatura's Stand-ins, latest named first */
	public function of(string $jefatura): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('jefatura', $query->createNamedParameter($jefatura)))
			->orderBy('id', 'DESC');
		return $this->findEntities($query);
	}
}
