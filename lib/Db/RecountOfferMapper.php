<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @template-extends QBMapper<RecountOffer> */
class RecountOfferMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'rh_recount_offers', RecountOffer::class);
	}

	/** @return list<RecountOffer> every Recount offer, newest first */
	public function all(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())->orderBy('id', 'DESC');
		return $this->findEntities($query);
	}

	/** The open Recount offer, its row locked until the transaction ends; null when none is open. */
	public function lockOpen(): ?RecountOffer {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('state', $query->createNamedParameter(RecountOffer::OPEN)))
			->orderBy('id', 'DESC')->setMaxResults(1)->forUpdate();
		try {
			return $this->findEntity($query);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function byId(int $id): ?RecountOffer {
		return $this->find($id, false);
	}

	/** The Recount offer, its row locked until the transaction ends; null when there is none. */
	public function lock(int $id): ?RecountOffer {
		return $this->find($id, true);
	}

	private function find(int $id, bool $lock): ?RecountOffer {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id)));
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
