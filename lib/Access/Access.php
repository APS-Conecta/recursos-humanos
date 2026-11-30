<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Access;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\StandInMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IUser;

/**
 * Who a person is to «Recursos Humanos» (recursos-humanos#1, Access). The roles that come from
 * Nextcloud groups are read here, from the cargo groups the suite's Provisionador creates
 * (gestion-aio teams.py): the HR officer, the Director and the Subdirector. Being a Jefatura comes
 * from the person records, and being a Stand-in today from the Stand-ins HR named; the Overview
 * groups come with a later ticket, and every page and API check goes through this class. A person's cargos, which «Personal» shows and
 * searches, are read here too.
 */
class Access {
	public const HR_OFFICER_GROUP = 'role-recursos-humanos';
	public const DIRECTOR_GROUP = 'role-director-cesfam';
	public const SUBDIRECTOR_GROUP = 'role-subdirector-jefe-tecnico';
	/** Every cargo group the Provisionador creates is role-<cargo>. */
	private const CARGO_GROUP = 'role-';

	public function __construct(
		private IGroupManager $groups,
		private PersonMapper $people,
		private StandInMapper $standIns,
		private ITimeFactory $time,
	) {
	}

	/** @return array{hrOfficer: bool, director: bool, subdirector: bool, jefatura: bool, standIn: bool} */
	public function rolesOf(string $uid): array {
		return [
			'hrOfficer' => $this->writes($uid),
			'director' => $this->isDirector($uid),
			'subdirector' => $this->isSubdirector($uid),
			'jefatura' => $this->people->isJefatura($uid),
			'standIn' => $this->standIns->standsInOn($uid, Day::today($this->time)),
		];
	}

	public function isDirector(string $uid): bool {
		return $this->groups->isInGroup($uid, self::DIRECTOR_GROUP);
	}

	public function isSubdirector(string $uid): bool {
		return $this->groups->isInGroup($uid, self::SUBDIRECTOR_GROUP);
	}

	/** @return list<string> the enabled accounts in the Director's cargo group, sorted */
	public function directors(): array {
		return $this->enabledIn(self::DIRECTOR_GROUP);
	}

	/** @return list<string> the enabled accounts in the Subdirector's cargo group, sorted */
	public function subdirectors(): array {
		return $this->enabledIn(self::SUBDIRECTOR_GROUP);
	}

	/** @return list<string> the enabled HR officers, sorted */
	public function hrOfficers(): array {
		return $this->enabledIn(self::HR_OFFICER_GROUP);
	}

	/** @return list<string> the enabled accounts in the group, sorted */
	private function enabledIn(string $group): array {
		$uids = [];
		foreach ($this->groups->get($group)?->getUsers() ?? [] as $user) {
			if ($user->isEnabled()) {
				$uids[] = $user->getUID();
			}
		}
		sort($uids);
		return $uids;
	}

	/** Whether $viewer reads every person's record, not only their own: the HR officers. */
	public function readsEveryone(string $viewer): bool {
		return $this->writes($viewer);
	}

	/** Whether $viewer writes person records: only HR does. */
	public function writes(string $viewer): bool {
		return $this->groups->isInGroup($viewer, self::HR_OFFICER_GROUP);
	}

	/** @return list<string> the names of the person's cargo groups, sorted */
	public function cargosOf(IUser $user): array {
		$cargos = [];
		foreach ($this->groups->getUserGroups($user) as $group) {
			if (str_starts_with($group->getGID(), self::CARGO_GROUP)) {
				$cargos[] = $group->getDisplayName();
			}
		}
		sort($cargos);
		return $cargos;
	}
}
