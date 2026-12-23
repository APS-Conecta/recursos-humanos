<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos;

use OCA\RecursosHumanos\Db\PersonMapper;
use OCP\IUserManager;

/**
 * An account as the API names one: its uid and the name a person reads. Once the account is gone,
 * that is the name its record keeps (a record outlives its account), or the uid itself without one.
 *
 * @psalm-import-type RecursosHumanosAccount from ResponseDefinitions
 */
class Accounts {
	public function __construct(
		private IUserManager $users,
		private PersonMapper $people,
	) {
	}

	/** @return RecursosHumanosAccount */
	public function view(string $uid): array {
		return ['uid' => $uid, 'name' => $this->name($uid)];
	}

	public function name(string $uid): string {
		return $this->users->getDisplayName($uid) ?? $this->people->byUid($uid)?->getName() ?? $uid;
	}
}
