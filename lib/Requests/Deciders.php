<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

use LogicException;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Audit;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Delegation;
use OCA\RecursosHumanos\Db\DelegationMapper;
use OCA\RecursosHumanos\Db\Person;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\RequestMapper;
use OCA\RecursosHumanos\Db\RuleVersion;
use OCA\RecursosHumanos\Db\StandIn;
use OCA\RecursosHumanos\Db\StandInMapper;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\OutOfOffice\OutOfOffice;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;

/**
 * Deciders (recursos-humanos#1, Modules): who decides a person's Requests today, and in what
 * capacity, and the Director's Delegation that lets a Jefatura decide.
 *
 * - **The assigned Jefatura decides «por delegación del Director/a»**; a Jefatura who is the
 *   Director decides as Director. While no Delegation is recorded, a Jefatura who is not the
 *   Director, and any Stand-in named for them, are passed over as an absent Jefatura is (#119).
 * - **Without a Jefatura, the Director decides «como Director/a»**: any account in the Director's
 *   cargo group.
 * - **The Director's own Requests are decided outside the app**: nobody decides them here, and HR
 *   registers them with the outside document's number and date.
 * - **The Stand-in chain** (#13), an establishment rule (ADR 0005): while a Stand-in HR named for
 *   the Jefatura runs, the Stand-in decides «como subrogante de» the Jefatura, except their own
 *   Requests; an absent Jefatura passes to the Director, and when every Director is absent, the
 *   Subdirector decides «(S)», except their own Requests. Absent means a Registered Request covers
 *   today, or the account is disabled.
 * - **The decider is read when asked**, never stored on the Request: a new Jefatura or Stand-in
 *   decides the pending Requests at once. The trail keeps who decided, and in what capacity.
 * - **The Delegation** is recorded by HR with the resolution's number and date; a new one is a new
 *   row, and the latest is in force.
 * - **«Mi equipo»** (#14): a Jefatura's team is the people whose Jefatura they are; while a
 *   Stand-in runs, the Stand-in leads that team too, themselves left out.
 *
 * @psalm-import-type RecursosHumanosDecider from ResponseDefinitions
 * @psalm-import-type RecursosHumanosDelegation from ResponseDefinitions
 * @psalm-import-type RecursosHumanosStandIn from ResponseDefinitions
 */
class Deciders {
	private const NUMBER_LENGTH = 64;

	private const ONLY_HR = 'Solo Recursos Humanos registra la delegación.';
	/** A reference's refusals, of the Delegation's resolution or of a Director's outside document. */
	private const NUMBER = 'Escribe el número %s.';
	private const LONG_NUMBER = 'El número %s va en a lo más 64 caracteres.';
	private const DATE = 'Elige la fecha %s.';
	private const FUTURE = 'La fecha %s no puede ser posterior a hoy.';
	private const RESOLUTION = 'de la resolución';
	private const OUTSIDE_DOCUMENT = 'del documento externo';

	private const NO_STAND_IN = 'Elige quién subroga a la jefatura.';
	private const STAND_IN_ACCOUNT = 'Esa persona no es una cuenta del establecimiento.';
	private const OWN_STAND_IN = 'Una jefatura no puede subrogarse a sí misma.';
	private const NOT_JEFATURA = 'Esta persona no es jefatura de nadie: asígnala como jefatura antes de nombrar quien la subrogue.';
	private const DIRECTOR_STAND_IN = 'Al Director/a no se le nombra subrogante: lo subroga el Subdirector/a.';

	public function __construct(
		private Access $access,
		private DelegationMapper $delegations,
		private StandInMapper $standIns,
		private RequestMapper $requests,
		private PersonMapper $people,
		private RuleBook $rules,
		private Notices $notices,
		private Accounts $accounts,
		private IUserManager $users,
		private ITimeFactory $time,
		private Audit $audit,
		private OutOfOffice $outOfOffice,
	) {
	}

	public function of(Person $person): Decider {
		$uid = $person->getUid();
		if ($this->access->isDirector($uid)) {
			return new Decider(Capacity::External, []);
		}
		$today = Day::today($this->time);
		$jefatura = $person->getJefatura();
		$chained = false;
		if ($jefatura !== null && !$this->access->isDirector($jefatura)) {
			// Both a Jefatura and a Stand-in decide on the Delegation.
			if ($this->delegation() !== null) {
				$standIn = $this->standIns->on($jefatura, $today)?->getStandIn();
				if ($standIn !== null && $standIn !== $uid) {
					return new Decider(Capacity::StandIn, [$standIn], $jefatura, true);
				}
				if (!$this->absent($jefatura, $today)) {
					return new Decider(Capacity::Delegation, [$jefatura]);
				}
			}
			// An absent Jefatura, or one without a Delegation, passes to the Director.
			$jefatura = null;
			$chained = true;
		}
		$directors = $jefatura === null ? $this->access->directors() : [$jefatura];
		$present = array_values(array_filter($directors, fn (string $director): bool => !$this->absent($director, $today)));
		if ($present === [] && !$this->access->isSubdirector($uid) && ($subdirectors = $this->access->subdirectors()) !== []) {
			return new Decider(Capacity::Subdirector, $subdirectors, null, true);
		}
		return new Decider(Capacity::Director, $present === [] ? $directors : $present, null, $chained);
	}

	/**
	 * «Mi equipo»: the records whose Jefatura is the viewer, or a Jefatura the viewer stands in for
	 * today, the viewer's own left out.
	 *
	 * @return list<Person>
	 */
	public function team(string $viewer): array {
		$jefaturas = $this->ledBy($viewer);
		return array_values(array_filter($this->people->all(), static fn (Person $person): bool => self::leads($jefaturas, $viewer, $person)));
	}

	/** Whether the person is in the viewer's «Mi equipo». */
	public function inTeam(string $viewer, Person $person): bool {
		return self::leads($this->ledBy($viewer), $viewer, $person);
	}

	/** @return list<string> the Jefaturas whose team the viewer leads today: their own, and those they stand in for */
	private function ledBy(string $viewer): array {
		return [$viewer, ...$this->standIns->jefaturasOn($viewer, Day::today($this->time))];
	}

	/** @param list<string> $jefaturas */
	private static function leads(array $jefaturas, string $viewer, Person $person): bool {
		return $person->getUid() !== $viewer && in_array($person->getJefatura(), $jefaturas, true);
	}

	/** @return RecursosHumanosDecider */
	public function view(Decider $decider): array {
		return [
			'capacity' => $decider->capacity->value,
			'accounts' => array_map($this->accounts->view(...), $decider->uids),
			'standsInFor' => $decider->standsInFor === null ? null : $this->accounts->view($decider->standsInFor),
		];
	}

	/** The establishment rule a decision the Stand-in chain moved cites (ADR 0005). */
	public function chain(): RuleVersion {
		$rule = $this->rules->at(RuleBook::STAND_IN_CHAIN, Day::today($this->time));
		if ($rule->value() !== ['absentJefatura' => 'director', 'absentDirector' => 'subdirector']) {
			throw new LogicException('The app ships no other reading of the Stand-in chain');
		}
		return $rule;
	}

	/**
	 * «Nombrar subrogante»: HR names who decides in place of the Jefatura from $from to $to, and
	 * the Stand-in hears of it.
	 *
	 * @throws Refused the Jefatura is the Director or nobody's, the Stand-in is missing, no account
	 *                 or the Jefatura, or the range is not two days in order
	 */
	public function name(string $actor, Person $jefatura, string $standIn, string $from, string $to): StandIn {
		$uid = $jefatura->getUid();
		if ($this->access->isDirector($uid)) {
			throw new Refused(self::DIRECTOR_STAND_IN);
		}
		if (!$this->people->isJefatura($uid)) {
			throw new Refused(self::NOT_JEFATURA);
		}
		$standIn = trim($standIn);
		if ($standIn === '') {
			throw new Refused(self::NO_STAND_IN);
		}
		if (!$this->users->userExists($standIn)) {
			throw new Refused(self::STAND_IN_ACCOUNT);
		}
		if ($standIn === $uid) {
			throw new Refused(self::OWN_STAND_IN);
		}
		[$first, $last] = Day::range($from, $to);
		$named = new StandIn();
		$named->setJefatura($uid);
		$named->setStandIn($standIn);
		$named->setStartsOn($first->format('Y-m-d'));
		$named->setEndsOn($last->format('Y-m-d'));
		$named->setSetBy($actor);
		$named->setSetAt($this->time->getTime());
		$this->standIns->insert($named);
		$this->notices->named($named, $this->accounts->name($uid));
		$this->audit->log('Stand-in %d named', $named->getId());
		$this->outOfOffice->sync($uid);
		return $named;
	}

	/** @return list<RecursosHumanosStandIn> the Stand-ins HR named for the Jefatura, latest first */
	public function standInsOf(string $jefatura): array {
		return array_map(fn (StandIn $named): array => [
			'id' => $named->getId(),
			'standIn' => $this->accounts->view($named->getStandIn()),
			'from' => $named->getStartsOn(),
			'to' => $named->getEndsOn(),
			'setBy' => $this->accounts->view($named->getSetBy()),
			'setAt' => $named->getSetAt(),
		], $this->standIns->of($jefatura));
	}

	/**
	 * A Director's outside document, as HR types it: its number and date.
	 *
	 * @return array{string, string}
	 * @throws Refused the number is missing or too long, or the date is not a day up to today
	 */
	public function outsideDocument(string $number, string $date): array {
		return $this->reference($number, $date, self::OUTSIDE_DOCUMENT);
	}

	/** The Delegation in force: the latest HR recorded. */
	public function delegation(): ?Delegation {
		return $this->delegations->latest();
	}

	/**
	 * The Delegations decisions were taken by, as their trail steps name them.
	 *
	 * @param list<int> $ids
	 * @return array<int, Delegation> by id
	 */
	public function delegations(array $ids): array {
		return $this->delegations->byIds($ids);
	}

	/**
	 * HR records the Delegation in force, by its resolution's number and date.
	 *
	 * @throws Forbidden not an HR officer
	 * @throws Refused the number is missing or too long, or the date is not a day up to today
	 */
	public function record(string $actor, string $number, string $date): Delegation {
		if (!$this->access->writes($actor)) {
			throw new Forbidden(self::ONLY_HR);
		}
		[$number, $day] = $this->reference($number, $date, self::RESOLUTION);
		$delegation = new Delegation();
		$delegation->setNumber($number);
		$delegation->setGrantedOn($day);
		$delegation->setRecordedBy($actor);
		$delegation->setRecordedAt($this->time->getTime());
		$this->delegations->insert($delegation);
		$this->audit->log('Delegation %d recorded', $delegation->getId());
		return $delegation;
	}

	/** @return RecursosHumanosDelegation */
	public function delegationView(Delegation $delegation): array {
		return [
			'number' => $delegation->getNumber(),
			'date' => $delegation->getGrantedOn(),
			'recordedBy' => $this->accounts->view($delegation->getRecordedBy()),
			'recordedAt' => $delegation->getRecordedAt(),
		];
	}

	/** Whether the account is away today: a Registered Request covers today, or it is disabled or gone. */
	private function absent(string $uid, string $today): bool {
		return $this->users->get($uid)?->isEnabled() !== true || $this->requests->registeredOn($uid, $today);
	}

	/**
	 * A reference's number and date, refused in the words of what it is $of.
	 *
	 * @return array{string, string}
	 * @throws Refused
	 */
	private function reference(string $number, string $date, string $of): array {
		$number = trim($number);
		if ($number === '') {
			throw new Refused(sprintf(self::NUMBER, $of));
		}
		if (mb_strlen($number) > self::NUMBER_LENGTH) {
			throw new Refused(sprintf(self::LONG_NUMBER, $of));
		}
		$day = Day::of($date, sprintf(self::DATE, $of))->format('Y-m-d');
		if ($day > Day::today($this->time)) {
			throw new Refused(sprintf(self::FUTURE, $of));
		}
		return [$number, $day];
	}
}
