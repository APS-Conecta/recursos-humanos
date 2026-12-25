<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Access;

use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Audit;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\StandInMapper;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\RecordSheet\TeamFolder;
use OCA\RecursosHumanos\Refused;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;

/**
 * Who a person is to «Recursos Humanos» (recursos-humanos#1, Access). The roles that come from
 * Nextcloud groups are read here, from the cargo groups the suite's Provisionador creates
 * (gestion-aio teams.py): the HR officer, the Director and the Subdirector. Being a Jefatura comes
 * from the person records, and being a Stand-in today from the Stand-ins HR named. The Jefaturas'
 * category group, also the Provisionador's, opens the Absences calendar. The Overview
 * groups are the Nextcloud groups an administrator picks (#15), kept in the app's config; their
 * members read everyone, as HR does, and write nothing. Every page and API check goes through this
 * class. A person's cargos, which «Personal» shows and searches, and the Jefatura their Team group
 * names, which the Initial load proposes, are read here too.
 */
class Access {
	public const HR_OFFICER_GROUP = 'role-recursos-humanos';
	public const DIRECTOR_GROUP = 'role-director-cesfam';
	public const SUBDIRECTOR_GROUP = 'role-subdirector-jefe-tecnico';
	/** The cargo category of every Jefatura's cargo, the Director's and the Subdirector's included. */
	private const JEFATURAS_GROUP = 'cat-jefaturas';
	/** Every cargo group the Provisionador creates is role-<cargo>. */
	private const CARGO_GROUP = 'role-';
	/** Every Team group the Provisionador creates is team-<slug>, administered by its jefatura's account alone. */
	private const TEAM_GROUP = 'team-';
	/** The app config key that holds the Overview groups' ids. */
	private const OVERVIEW_GROUPS = 'overview_groups';

	private const ONLY_ADMIN = 'Solo un administrador de Nextcloud elige los grupos con vista general.';
	private const NO_GROUP = 'Elige grupos que existan en Nextcloud.';

	public function __construct(
		private IGroupManager $groups,
		private IAppConfig $config,
		private PersonMapper $people,
		private StandInMapper $standIns,
		private ITimeFactory $time,
		private TeamFolder $folder,
		private Audit $audit,
	) {
	}

	/** @return array{hrOfficer: bool, director: bool, subdirector: bool, jefatura: bool, standIn: bool, overview: bool, administrator: bool} */
	public function rolesOf(string $uid): array {
		return [
			'hrOfficer' => $this->writes($uid),
			'director' => $this->isDirector($uid),
			'subdirector' => $this->isSubdirector($uid),
			'jefatura' => $this->people->isJefatura($uid),
			'standIn' => $this->standIns->standsInOn($uid, Day::today($this->time)),
			'overview' => $this->inOverviewGroup($uid),
			'administrator' => $this->groups->isAdmin($uid),
		];
	}

	/**
	 * «Ajustes › Grupos con vista general»: the Overview groups and every Nextcloud group an
	 * administrator may pick, each sorted by name.
	 *
	 * @return array{groups: list<array{id: string, name: string}>, choices: list<array{id: string, name: string}>}
	 * @throws Forbidden not an administrator
	 */
	public function overviewGroups(string $viewer): array {
		$this->mustAdminister($viewer);
		$picked = $this->picked();
		$choices = array_map(static fn (IGroup $group): array => ['id' => $group->getGID(), 'name' => $group->getDisplayName()], $this->groups->search(''));
		usort($choices, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));
		return ['groups' => array_values(array_filter($choices, static fn (array $group): bool => in_array($group['id'], $picked, true))), 'choices' => $choices];
	}

	/**
	 * An administrator picks the Overview groups, replacing the earlier pick; none leaves HR alone
	 * reading everyone. The restricted folder's grants follow the pick at once: a picked group gains
	 * one and a group taken out of the pick loses it (TeamFolder).
	 *
	 * @param list<string> $groups the groups' ids
	 * @return array{groups: list<array{id: string, name: string}>, choices: list<array{id: string, name: string}>}
	 * @throws Forbidden not an administrator
	 * @throws Refused a group Nextcloud does not have
	 */
	public function pickOverviewGroups(string $actor, array $groups): array {
		$this->mustAdminister($actor);
		$ids = array_values(array_unique($groups));
		foreach ($ids as $id) {
			if (!is_string($id) || !$this->groups->groupExists($id)) {
				throw new Refused(self::NO_GROUP);
			}
		}
		$dropped = array_values(array_diff($this->picked(), $ids));
		$this->config->setValueArray(Application::APP_ID, self::OVERVIEW_GROUPS, $ids);
		$this->folder->keepGroups($ids, $dropped);
		$this->audit->log('Overview groups set');
		return $this->overviewGroups($actor);
	}

	/** Whether $uid is in one of the Overview groups. */
	private function inOverviewGroup(string $uid): bool {
		foreach ($this->picked() as $group) {
			if ($this->groups->isInGroup($uid, $group)) {
				return true;
			}
		}
		return false;
	}

	/** @return list<string> the Overview groups' ids, as an administrator picked them */
	public function picked(): array {
		return array_values(array_filter($this->config->getValueArray(Application::APP_ID, self::OVERVIEW_GROUPS), 'is_string'));
	}

	/** @throws Forbidden */
	private function mustAdminister(string $viewer): void {
		if (!$this->groups->isAdmin($viewer)) {
			throw new Forbidden(self::ONLY_ADMIN);
		}
	}

	public function isDirector(string $uid): bool {
		return $this->groups->isInGroup($uid, self::DIRECTOR_GROUP);
	}

	public function isSubdirector(string $uid): bool {
		return $this->groups->isInGroup($uid, self::SUBDIRECTOR_GROUP);
	}

	/** Whether $uid opens the Absences calendar: only the Jefaturas (cat-jefaturas) and the Dirección, the Director and the Subdirector. */
	public function opensAbsencesCalendar(string $uid): bool {
		return $this->groups->isInGroup($uid, self::JEFATURAS_GROUP) || $this->isDirector($uid) || $this->isSubdirector($uid);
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

	/**
	 * @return list<string> the enabled accounts in the group, sorted, as its members are now: a
	 *                      background-job worker runs for long, and getUsers() keeps the members it read first.
	 */
	private function enabledIn(string $group): array {
		$uids = [];
		foreach ($this->groups->get($group)?->searchUsers('') ?? [] as $user) {
			if ($user->isEnabled()) {
				$uids[] = $user->getUID();
			}
		}
		sort($uids);
		return $uids;
	}

	/** Whether $viewer reads every person's record, not only their own: the HR officers and the Overview groups' members. */
	public function readsEveryone(string $viewer): bool {
		return $this->writes($viewer) || $this->inOverviewGroup($viewer);
	}

	/** Whether $viewer writes person records: only HR does. */
	public function writes(string $viewer): bool {
		return $this->groups->isInGroup($viewer, self::HR_OFFICER_GROUP);
	}

	/** Whether $viewer reads «Puesta en marcha»: the HR officers and Nextcloud's administrators, who fix its lines. */
	public function readsSetup(string $viewer): bool {
		return $this->writes($viewer) || $this->groups->isAdmin($viewer);
	}

	/** «name» (id): a cargo group as Nextcloud's account settings show it. */
	public function groupLabel(string $group): string {
		return '«' . ($this->groups->get($group)?->getDisplayName() ?? $group) . "» ($group)";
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

	/** The enabled account that alone administers the person's one Team group, null when there is no such account or it is their own. */
	public function teamJefatura(IUser $user): ?string {
		$teams = array_values(array_filter($this->groups->getUserGroups($user), static fn (IGroup $group): bool => str_starts_with($group->getGID(), self::TEAM_GROUP)));
		$admins = count($teams) === 1 ? array_values($this->groups->getSubAdmin()->getGroupsSubAdmins($teams[0])) : [];
		return count($admins) === 1 && $admins[0]->isEnabled() && $admins[0]->getUID() !== $user->getUID() ? $admins[0]->getUID() : null;
	}
}
