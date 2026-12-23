<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\IDBConnection;

/** What the app last wrote as each person's Out-of-office, one row per account. */
class OutOfOfficeMapper {
	private const TABLE = 'rh_out_of_office';

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/** @return array{string, string, ?string}|null the first day, last day and replacement written; null when none is remembered */
	public function written(string $uid): ?array {
		$query = $this->db->getQueryBuilder();
		$query->select('first_day', 'last_day', 'replacement')->from(self::TABLE)
			->where($query->expr()->eq('uid', $query->createNamedParameter($uid)));
		$result = $query->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : [$row['first_day'], $row['last_day'], $row['replacement']];
	}

	public function remember(string $uid, string $first, string $last, ?string $replacement): void {
		$this->forget($uid);
		$query = $this->db->getQueryBuilder();
		$query->insert(self::TABLE)->values(['uid' => $query->createNamedParameter($uid), 'first_day' => $query->createNamedParameter($first),
			'last_day' => $query->createNamedParameter($last), 'replacement' => $query->createNamedParameter($replacement)])->executeStatement();
	}

	public function forget(string $uid): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)->where($query->expr()->eq('uid', $query->createNamedParameter($uid)))->executeStatement();
	}

	/** @return list<string> the accounts with a remembered Out-of-office */
	public function uids(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('uid')->from(self::TABLE);
		$result = $query->executeQuery();
		$uids = array_column($result->fetchAll(), 'uid');
		$result->closeCursor();
		return $uids;
	}
}
