<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Request> */
class RequestMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'rh_requests', Request::class);
	}

	public function byId(int $id): ?Request {
		return $this->find($id, false);
	}

	/**
	 * Marks the Request's Reminder of $kind as sent; false when it already was. Its caller holds
	 * the Request's row lock, so no two runs mark one.
	 */
	public function remind(int $id, string $kind): bool {
		$query = $this->db->getQueryBuilder();
		$query->select('request_id')->from('rh_reminders')
			->where($query->expr()->eq('request_id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('kind', $query->createNamedParameter($kind)));
		$result = $query->executeQuery();
		$sent = $result->fetchOne() !== false;
		$result->closeCursor();
		if ($sent) {
			return false;
		}
		$insert = $this->db->getQueryBuilder();
		$insert->insert('rh_reminders')->values(['request_id' => $insert->createNamedParameter($id, IQueryBuilder::PARAM_INT), 'kind' => $insert->createNamedParameter($kind)])
			->executeStatement();
		return true;
	}

	/** The Request, its row locked until the transaction ends, so a registration waits for it. */
	public function lock(int $id): ?Request {
		return $this->find($id, true);
	}

	/** The next Receipt folio, now the Request's: one counter row per folio, so no two Requests share one. */
	public function nextFolio(int $id): int {
		$query = $this->db->getQueryBuilder();
		$query->insert('rh_folios')->values(['request_id' => $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)])->executeStatement();
		return $query->getLastInsertId();
	}

	private function find(int $id, bool $lock): ?Request {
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

	/** @return list<Request> the person's Requests, newest first */
	public function of(string $uid): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('uid', $query->createNamedParameter($uid)))
			->orderBy('id', 'DESC');
		return $this->findEntities($query);
	}

	/** @return list<Request> everyone's Requests, oldest first */
	public function all(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())->orderBy('id', 'ASC');
		return $this->findEntities($query);
	}

	/** @return list<Request> everyone's Requests with a day from $from to $to, oldest first; an Accumulation has no day */
	public function during(string $from, string $to): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('kind', $query->createNamedParameter('leave')))
			->andWhere($query->expr()->lte('starts_on', $query->createNamedParameter($to)))
			->andWhere($query->expr()->gte('ends_on', $query->createNamedParameter($from)))
			->orderBy('id', 'ASC');
		return $this->findEntities($query);
	}

	/** Whether a Registered Request of the person covers $day: a registered absence; an Accumulation covers no day. */
	public function registeredOn(string $uid, string $day): bool {
		$query = $this->db->getQueryBuilder();
		$query->select('id')->from($this->getTableName())
			->where($query->expr()->eq('uid', $query->createNamedParameter($uid)))
			->andWhere($query->expr()->eq('kind', $query->createNamedParameter('leave')))
			->andWhere($query->expr()->eq('state', $query->createNamedParameter('registered')))
			->andWhere($query->expr()->lte('starts_on', $query->createNamedParameter($day)))
			->andWhere($query->expr()->gte('ends_on', $query->createNamedParameter($day)))
			->setMaxResults(1);
		$result = $query->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/**
	 * @param list<string> $states
	 * @param string|null $cancellation only those whose Cancellation is there; null for any
	 * @return list<Request> everyone's Requests in these states, oldest first
	 */
	public function inStates(array $states, ?string $cancellation = null): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->in('state', $query->createNamedParameter($states, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('id', 'ASC');
		if ($cancellation !== null) {
			$query->andWhere($query->expr()->eq('cancellation', $query->createNamedParameter($cancellation)));
		}
		return $this->findEntities($query);
	}

	/** Moves the Request from $from to $to; false when it is no longer in $from, as another decider got there first. */
	public function move(int $id, string $from, string $to): bool {
		$query = $this->db->getQueryBuilder();
		$query->update($this->getTableName())
			->set('state', $query->createNamedParameter($to))
			->where($query->expr()->eq('id', $query->createNamedParameter($id)))
			->andWhere($query->expr()->eq('state', $query->createNamedParameter($from)));
		return $query->executeStatement() === 1;
	}
}
