<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\People;

use APS\Common\Text;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Audit;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Movement;
use OCA\RecursosHumanos\Db\Person;
use OCA\RecursosHumanos\Db\PersonLogEntry;
use OCA\RecursosHumanos\Db\PersonLogMapper;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\RegimeLine;
use OCA\RecursosHumanos\Db\RegimeLineMapper;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Ledger\Grants;
use OCA\RecursosHumanos\Ledger\LeaveType;
use OCA\RecursosHumanos\Ledger\Ledger;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\Ledger\MovementKind;
use OCA\RecursosHumanos\Ledger\Recount;
use OCA\RecursosHumanos\Reason;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\Requests\Deciders;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Spanish;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;

/**
 * People (recursos-humanos#1, People): the person record and its «Falta completar» state.
 *
 * - **Every enabled account has a record** (#114), which the app makes with default values when
 *   the account is created, on upgrade and in the hourly run (giveDefaultRecords()); HR corrects
 *   it. A record is «Falta completar» while it misses what HR sets by hand (a mid-year joiner's
 *   Administrative days, Grants). A retired (disabled) account stays listed only while it has a
 *   record, and a record outlives its account: nothing is ever deleted.
 * - **A new record grants the year** (Grants), and the record shows its Movements,
 *   this year's Balances and Available days, and who decides the person's Requests.
 * - **The account keys the record** (ADR 0007), which keeps a copy of the account's name.
 * - **A Regime change is a new dated line**; the earlier ones stay. The line that began on the
 *   start date is the record's own: a start date correction moves it (carried()) and a change
 *   dated on it replaces its Regime (newLine()).
 * - **A start date or prior public service correction, or a Regime change, goes through the Recount** (#18): HR previews
 *   each year's difference in the grants, and confirming writes it with HR's reason, without
 *   notifications (Recount).
 * - **HR corrects a Balance** with a required reason, as a correction Movement (ADR 0001).
 * - **The record keeps its own trail**: who made it, who changed its Regime, when and why,
 *   who assigned its Jefatura and who changed its shift; a new Jefatura decides the pending
 *   Requests at once (Deciders).
 * - **A Jefatura's record lists their Stand-ins** with the date ranges HR named (Deciders).
 * - **«Mi equipo»** (#14): a Jefatura, or a Stand-in while their range runs, reads their team's
 *   records, each with this year's Balances and Available days, the Requests waiting for a
 *   decision and the next absences (Deciders, Requests).
 * - **«Personal»** (#15) lists each record with this year's Balances, Available days and Years
 *   of service.
 * - **The Initial load** (#118) corrects records in bulk: a row's changes are previewed by
 *   loadPreview() and saved by load(), through the sidebar's corrections.
 * - **Only HR writes**; everyone reads their own record, a Jefatura or an active Stand-in their
 *   team's, and HR and the Overview groups everyone's (Access).
 *
 * @psalm-import-type RecursosHumanosPerson from ResponseDefinitions
 * @psalm-import-type RecursosHumanosDays from ResponseDefinitions
 * @psalm-import-type RecursosHumanosPersonItem from ResponseDefinitions
 * @psalm-import-type RecursosHumanosStaffEntry from ResponseDefinitions
 * @psalm-import-type RecursosHumanosTeamMember from ResponseDefinitions
 * @psalm-import-type RecursosHumanosTrailStep from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRecountLine from ResponseDefinitions
 * @psalm-type LoadChanges = array{startDate?: string, priorMonths?: int, regime?: string, shift?: bool, jefatura?: string}
 */
class People {
	use TTransactional;

	/** The trail's kinds of step. */
	/** The first step of a record the app made with default values, whose actor is APP. */
	private const DEFAULTS = 'default';
	/** The actor of what the app does on its own: no account has an empty uid. */
	private const APP = '';
	private const REGIME = 'regime';
	private const JEFATURA = 'jefatura';
	private const START_DATE = 'startDate';
	private const PRIOR_SERVICE = 'priorService';
	private const SHIFT = 'shift';
	/** The most days, and hours, one correction adds or takes: a year's. */
	private const MOST_DAYS = 366;
	private const MOST_HOURS = 366 * 24;

	private const ONLY_HR = 'Solo Recursos Humanos cambia las fichas del personal.';
	private const NO_PERSON = 'No encontramos a esa persona.';
	/** Also the Initial load's. */
	public const NO_ACCOUNT = 'No encontramos esa cuenta.';
	/** The reason of every correction the Initial load saves. */
	private const LOAD_REASON = 'Carga inicial';
	private const SEVERAL_REGIMES = 'Esta ficha tiene más de un régimen: cámbialo desde su ficha, en «Personal».';
	private const START = 'Elige la fecha de ingreso.';
	/** Also the Initial load's, for a cell that is no whole number. */
	public const PRIOR = 'El servicio público anterior va en meses: un número entero desde 0.';
	private const REGIME_KIND = 'Elige el régimen: Estatuto APS u Honorarios / sin derecho.';
	private const REGIME_FROM = 'Elige la fecha desde la que rige el régimen.';
	private const SAME_DATE = 'Ya hay un régimen desde esa fecha.';
	private const AFTER_START = 'El régimen debe regir desde la fecha de ingreso o antes.';
	private const BEFORE_FIRST = 'Esa fecha es anterior al primer régimen de la ficha.';
	private const SAME_REGIME = 'Ese ya es su régimen en esa fecha.';
	private const REASON = 'Escribe el motivo: queda en el recorrido de la ficha.';
	private const SAME_START = 'Esa ya es su fecha de ingreso.';
	private const RECOUNT_START = 'Recálculo por la fecha de ingreso corregida: %s';
	private const SAME_PRIOR = 'Ese ya es su servicio público anterior.';
	private const RECOUNT_PRIOR = 'Recálculo por el servicio público anterior corregido: %s';
	/** A hundred years: far past any career, and the service dates stay real days. */
	private const MOST_MONTHS = 1200;
	private const OVER_MOST_MONTHS = 'El servicio público anterior va en a lo más %d meses.';
	private const RECOUNT_REGIME = 'Recálculo por el cambio de régimen: %s';
	private const CORRECTION_REASON = 'Escribe el motivo de la corrección: queda en sus movimientos.';
	private const CORRECTION_TYPE = 'Elige un tipo de permiso con saldo.';
	private const CORRECTION_PERIOD = 'Elige un periodo desde el año de ingreso hasta %d.';
	private const CORRECTION_DAYS = 'Los días van de -366 a 366, sin 0, en días enteros o medios días.';
	private const CORRECTION_HOURS = 'Las horas van de -8784 a 8784, sin 0, en horas enteras o medias horas.';
	private const BALANCE = 'El saldo de %s %d va de 0 a %s, en %s: lo que ese año le concede hasta hoy.';
	private const NO_JEFATURA = 'Esa jefatura no es una cuenta del establecimiento.';
	private const OWN_JEFATURA = 'Una persona no puede ser su propia jefatura.';

	public function __construct(
		private PersonMapper $people,
		private RegimeLineMapper $regimes,
		private PersonLogMapper $log,
		private Grants $grants,
		private Ledger $ledger,
		private Recount $recount,
		private RuleBook $rules,
		private Requests $requests,
		private Deciders $deciders,
		private Access $access,
		private Accounts $accounts,
		private IUserManager $users,
		private ITimeFactory $time,
		private IDBConnection $db,
		private Audit $audit,
	) {
	}

	/**
	 * «Personal», by viewer: every account for HR and the Overview groups, sorted by name; only
	 * their own for anyone else. Each record comes with this year's Balances, Available days and
	 * Years of service.
	 *
	 * @return list<RecursosHumanosStaffEntry>
	 */
	public function listFor(string $viewer): array {
		$today = $this->today();
		if (!$this->access->readsEveryone($viewer)) {
			return [$this->entry($viewer, $this->users->get($viewer), $this->people->byUid($viewer), $this->regimes->of($viewer), $today)];
		}

		$records = [];
		foreach ($this->people->all() as $person) {
			$records[$person->getUid()] = $person;
		}
		$lines = [];
		foreach ($this->regimes->all() as $line) {
			$lines[$line->getUid()][] = $line;
		}
		$accounts = [];
		$this->users->callForAllUsers(static function (IUser $user) use (&$accounts, $records): void {
			if ($user->isEnabled() || isset($records[$user->getUID()])) {
				$accounts[$user->getUID()] = $user;
			}
		});
		foreach (array_keys($records) as $uid) {
			$accounts[$uid] ??= null;
		}

		$items = [];
		foreach ($accounts as $uid => $user) {
			$items[] = $this->entry((string)$uid, $user, $records[$uid] ?? null, $lines[$uid] ?? [], $today);
		}
		return self::byName($items);
	}

	/**
	 * «Mi equipo»: the viewer's team (Deciders), sorted by name, each with this year's Balances
	 * and Available days, the Requests waiting for a decision and the next absences.
	 *
	 * @return list<RecursosHumanosTeamMember>
	 */
	public function team(string $viewer): array {
		$today = $this->today();
		$members = [];
		foreach ($this->deciders->team($viewer) as $person) {
			$uid = $person->getUid();
			$lines = $this->regimes->of($uid);
			$members[] = $this->item($uid, $this->users->get($uid), $person, $lines, $today)
				+ ['days' => $this->days($person, $lines, $this->ledger->of($uid), $today)]
				+ $this->requests->ofTeamMember($viewer, $uid);
		}
		return self::byName($members);
	}

	/**
	 * One record, by account: the viewer's own, or anyone's for HR.
	 *
	 * @return RecursosHumanosPerson
	 * @throws DoesNotExistException no record, or not the viewer's to read
	 */
	public function one(string $viewer, string $uid): array {
		return $this->view($this->visible($viewer, $uid));
	}

	/**
	 * The viewer's own record, as «Mis días» shows it; null until the app has made it.
	 *
	 * @return RecursosHumanosPerson|null
	 */
	public function mine(string $viewer): ?array {
		$person = $this->people->byUid($viewer);
		return $person === null ? null : $this->view($person);
	}

	/**
	 * Gives every enabled account without a record its default one (giveDefaultRecord()).
	 *
	 * @return int how many records were made
	 */
	public function giveDefaultRecords(string $day): int {
		$recorded = [];
		foreach ($this->people->all() as $person) {
			$recorded[$person->getUid()] = true;
		}
		$made = 0;
		$this->users->callForAllUsers(function (IUser $user) use ($day, $recorded, &$made): void {
			if (!isset($recorded[$user->getUID()]) && $this->giveDefaultRecord($user, $day)) {
				$made++;
			}
		});
		return $made;
	}

	/**
	 * Gives an enabled account without a record one with the default values: it starts on $day,
	 * under the Estatuto APS from then, with no prior public service, shift or Jefatura, and holds
	 * the grants due by $day.
	 *
	 * @return bool whether a record was made
	 */
	public function giveDefaultRecord(IUser $user, string $day): bool {
		$uid = $user->getUID();
		if (!$user->isEnabled() || $this->people->byUid($uid) !== null) {
			return false;
		}
		$person = new Person();
		$person->setUid($uid);
		$person->setName($user->getDisplayName());
		$person->setStartDate($day);
		$person->setPriorMonths(0);
		$person->setShift(false);
		return $this->insert($person, $this->line($uid, Regime::EstatutoAps->value, $day), $day);
	}

	/**
	 * Inserts a default record with its first Regime line, its trail step and the grants due by
	 * $day, all or none.
	 *
	 * @return bool false when the account got its record first
	 */
	private function insert(Person $person, RegimeLine $line, string $day): bool {
		try {
			$this->atomic(function () use ($person, $line, $day): void {
				$this->people->insert($person);
				$this->regimes->insert($line);
				$this->log->insert($this->step($line, self::DEFAULTS, self::APP, null));
				$this->grants->due($person, [$line], $day);
			}, $this->db);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return false;
		}
		return true;
	}

	/**
	 * «Cambiar régimen»: a new dated Regime line with its reason, or, dated on the start date, the
	 * new Regime of the line that began then; the earlier lines stay, and so do the Movements
	 * written under them. The Recount writes what it changes in the grants, as regimeRecount()
	 * previews it.
	 *
	 * @return RecursosHumanosPerson
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused see newLine(), no reason or a long one
	 */
	public function changeRegime(string $actor, string $uid, string $regime, string $from, string $reason): array {
		$this->mustWrite($actor);
		try {
			$person = $this->atomic(function () use ($actor, $uid, $regime, $from, $reason): Person {
				$person = $this->locked($actor, $uid);
				$lines = $this->regimes->of($person->getUid());
				$line = $this->newLine($person, $lines, $regime, $from);
				$reason = Reason::required($reason, self::REASON);
				$this->recount->apply($actor, $person, $lines, $person, self::withLine($lines, $line), sprintf(self::RECOUNT_REGIME, $reason),
					function () use ($line, $actor, $reason): void {
						$line->getId() === null ? $this->regimes->insert($line) : $this->regimes->update($line);
						$this->log->insert($this->step($line, self::REGIME, $actor, $reason));
					});
				return $person;
			}, $this->db);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			throw new Refused(self::SAME_DATE);
		}
		$this->audit->log('Regime changed in record %d', $person->getId());
		return $this->view($person);
	}

	/**
	 * The Recount a Regime change would write, year by year; nothing is written.
	 *
	 * @return list<RecursosHumanosRecountLine>
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused see newLine()
	 */
	public function regimeRecount(string $actor, string $uid, string $regime, string $from): array {
		$this->mustWrite($actor);
		$person = $this->visible($actor, $uid);
		$lines = $this->regimes->of($person->getUid());
		return $this->recount->differences($person, $lines, $person, self::withLine($lines, $this->newLine($person, $lines, $regime, $from)));
	}

	/**
	 * «Corregir fecha de ingreso»: HR corrects the start date with a reason the record's trail
	 * keeps, and the Recount writes what it changes in the grants, as startDateRecount() previews it.
	 *
	 * @return RecursosHumanosPerson
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused no day, the start date it already has, no reason or a long one
	 */
	public function correctStartDate(string $actor, string $uid, string $startDate, string $reason): array {
		$person = $this->amend($actor, $uid, fn (Person $person): Person => $this->withStartDate($person, $startDate), $reason,
			self::RECOUNT_START, self::START_DATE, static fn (Person $corrected): array => ['startDate' => $corrected->getStartDate()]);
		$this->audit->log('Start date corrected in record %d', $person->getId());
		return $this->view($person);
	}

	/**
	 * The Recount a start date correction would write, year by year; nothing is written.
	 *
	 * @return list<RecursosHumanosRecountLine>
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused no day, or the start date it already has
	 */
	public function startDateRecount(string $actor, string $uid, string $startDate): array {
		return $this->amendment($actor, $uid, fn (Person $person): Person => $this->withStartDate($person, $startDate));
	}

	/**
	 * «Corregir servicio anterior»: HR corrects the prior public service with a reason the
	 * record's trail keeps, and the Recount writes what it changes in the grants, as
	 * priorServiceRecount() previews it.
	 *
	 * @return RecursosHumanosPerson
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused no whole number of months from 0, the months it already has, no reason or a long one
	 */
	public function correctPriorService(string $actor, string $uid, float $priorMonths, string $reason): array {
		$person = $this->amend($actor, $uid, fn (Person $person): Person => $this->withPriorMonths($person, $priorMonths), $reason,
			self::RECOUNT_PRIOR, self::PRIOR_SERVICE, static fn (Person $corrected): array => ['priorMonths' => $corrected->getPriorMonths()]);
		$this->audit->log('Prior service corrected in record %d', $person->getId());
		return $this->view($person);
	}

	/**
	 * The Recount a prior public service correction would write, year by year; nothing is written.
	 *
	 * @return list<RecursosHumanosRecountLine>
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused no whole number of months from 0, or the months it already has
	 */
	public function priorServiceRecount(string $actor, string $uid, float $priorMonths): array {
		return $this->amendment($actor, $uid, fn (Person $person): Person => $this->withPriorMonths($person, $priorMonths));
	}

	/**
	 * A correction of the person's record through the Recount (ADR 0001): under the row lock, saves
	 * what $change makes of it with its trail step and writes the Recount's Movements.
	 *
	 * @param callable(Person): Person $change the corrected copy, not saved; refuses a wrong value
	 * @param callable(Person): array<string, string|int> $detail what the trail step keeps of the corrected record
	 * @return Person the corrected record
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused see $change; no reason or a long one
	 */
	private function amend(string $actor, string $uid, callable $change, string $reason, string $movementReason, string $kind, callable $detail): Person {
		$this->mustWrite($actor);
		return $this->atomic(function () use ($actor, $uid, $change, $reason, $movementReason, $kind, $detail): Person {
			$person = $this->locked($actor, $uid);
			$corrected = $change($person);
			$reason = Reason::required($reason, self::REASON);
			$lines = $this->regimes->of($person->getUid());
			$correctedLines = self::carried($lines, $person, $corrected);
			$this->recount->apply($actor, $person, $lines, $corrected, $correctedLines, sprintf($movementReason, $reason),
				function () use ($corrected, $correctedLines, $actor, $reason, $kind, $detail): void {
					$this->people->update($corrected);
					// Writes only the fields carried() changed.
					array_map($this->regimes->update(...), $correctedLines);
					$entry = $this->trailEntry($corrected->getUid(), $kind, $actor, $detail($corrected));
					$entry->setNote($reason);
					$this->log->insert($entry);
				});
			return $corrected;
		}, $this->db);
	}

	/**
	 * The Recount amend() would write for $change; nothing is written.
	 *
	 * @param callable(Person): Person $change see amend()
	 * @return list<RecursosHumanosRecountLine>
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused see $change
	 */
	private function amendment(string $actor, string $uid, callable $change): array {
		$this->mustWrite($actor);
		$person = $this->visible($actor, $uid);
		$lines = $this->regimes->of($person->getUid());
		$corrected = $change($person);
		return $this->recount->differences($person, $lines, $corrected, self::carried($lines, $person, $corrected));
	}

	/**
	 * The record as an Initial load row's $changes correct it, checked as load() would and not
	 * saved, with the one Recount they make.
	 *
	 * @param LoadChanges $changes
	 * @return array{Person, list<RegimeLine>, list<RecursosHumanosRecountLine>}
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused a change the sidebar would refuse, or a Regime change on a record with more than one Regime line
	 */
	public function loadPreview(string $actor, string $uid, array $changes): array {
		$this->mustWrite($actor);
		$person = $this->visible($actor, $uid);
		$lines = $this->regimes->of($person->getUid());
		$corrected = $person;
		if (isset($changes['startDate'])) {
			$corrected = $this->withStartDate($corrected, $changes['startDate']);
		}
		if (isset($changes['priorMonths'])) {
			$corrected = $this->withPriorMonths($corrected, $changes['priorMonths']);
		}
		$correctedLines = self::carried($lines, $person, $corrected);
		if (isset($changes['regime'])) {
			self::oneLine($lines);
			$correctedLines = self::withLine($correctedLines, $this->newLine($corrected, $correctedLines, $changes['regime'], $corrected->getStartDate()));
		}
		if (isset($changes['jefatura'])) {
			$this->jefatura($person->getUid(), $changes['jefatura']);
		}
		return [$corrected, $correctedLines, $this->recount->differences($person, $lines, $corrected, $correctedLines)];
	}

	/**
	 * Saves an Initial load row, all or none: under the record's lock, each change as the sidebar's
	 * correction with the reason «Carga inicial» (a Regime from the start date), then each typed
	 * Balance that differs from the result as a «Carga inicial» Movement.
	 *
	 * @param LoadChanges $changes
	 * @param list<array{LeaveType, int, float, string}> $balances each typed Balance: its Leave type, period, Balance and reason
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused see loadPreview() and correctBalanceTo()
	 */
	public function load(string $actor, string $uid, array $changes, array $balances): void {
		$this->mustWrite($actor);
		$this->atomic(function () use ($actor, $uid, $changes, $balances): void {
			$uid = $this->locked($actor, $uid)->getUid();
			if (isset($changes['regime'])) {
				self::oneLine($this->regimes->of($uid));
			}
			if (isset($changes['startDate'])) {
				$this->correctStartDate($actor, $uid, $changes['startDate'], self::LOAD_REASON);
			}
			if (isset($changes['priorMonths'])) {
				$this->correctPriorService($actor, $uid, $changes['priorMonths'], self::LOAD_REASON);
			}
			if (isset($changes['regime'])) {
				$this->changeRegime($actor, $uid, $changes['regime'], $this->locked($actor, $uid)->getStartDate(), self::LOAD_REASON);
			}
			if (isset($changes['shift'])) {
				$this->changeShift($actor, $uid, $changes['shift']);
			}
			if (isset($changes['jefatura'])) {
				$this->assignJefatura($actor, $uid, $changes['jefatura']);
			}
			foreach ($balances as [$type, $period, $balance, $reason]) {
				$this->correctBalanceTo($actor, $uid, $type, $period, $balance, $reason);
			}
		}, $this->db);
	}

	/**
	 * «Corregir saldo»: HR adds or takes days or hours of one Leave type in one period, with a
	 * reason, as a correction Movement dated today; one for a Closed year is written in the
	 * current year (Ledger::correct).
	 *
	 * @return RecursosHumanosPerson
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused no Leave type with a Balance, a period outside the person's years, days or
	 *                 hours out of range, no reason or a long one
	 */
	public function correctBalance(string $actor, string $uid, string $leaveType, int $period, float $days, string $reason): array {
		$this->mustWrite($actor);
		[$person, $movement] = $this->atomic(function () use ($actor, $uid, $leaveType, $period, $days, $reason): array {
			$person = $this->locked($actor, $uid);
			return [$person, $this->correct($actor, $person, $leaveType, $period, $days, $reason)];
		}, $this->db);
		$this->corrected($movement);
		return $this->view($person);
	}

	/**
	 * An Initial load's typed Balance (load()): under the record's lock, the typed $balance is
	 * checked against what its period grants (granted()), and what it differs from the Balance is
	 * written as one «Carga inicial» Movement, nothing when it does not differ.
	 *
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused see granted() and correctBalance()
	 */
	private function correctBalanceTo(string $actor, string $uid, LeaveType $type, int $period, float $balance, string $reason): void {
		$person = $this->locked($actor, $uid);
		$this->granted($person, $this->regimes->of($uid), $type, $period, $balance);
		$difference = $balance - $this->ledger->balance($this->ledger->of($uid), $period, $type)['balance'];
		if ($difference !== 0.0) {
			$this->corrected($this->correct($actor, $person, $type->id(), $period, $difference, $reason, MovementKind::InitialLoad));
		}
	}

	/**
	 * What the grants of $period give the person of $type by today, a typed Balance's most: an
	 * earlier period's, all due by its 31 December (Grants::owedBy).
	 *
	 * @param list<RegimeLine> $lines the person's, oldest first
	 * @throws Refused $balance below 0, above it, or not in whole or half steps
	 */
	public function granted(Person $person, array $lines, LeaveType $type, int $period, float $balance): float {
		$today = $this->today();
		$most = $this->grants->owedBy($person, $lines, $period, $period === Day::year($today) ? $today : "$period-12-31")[$type->id()] ?? 0.0;
		if ($balance < 0 || $balance > $most || !Measure::inHalfSteps($balance)) {
			throw new Refused(sprintf(self::BALANCE, $type->title(), $period, Spanish::number($most),
				$type->measure() === Measure::Hours ? 'horas enteras o medias horas' : 'días enteros o medios días'));
		}
		return $most;
	}

	/**
	 * «Asignar jefatura»: HR assigns or changes the person's Jefatura, or leaves them without one;
	 * their pending Requests go to the new decider.
	 *
	 * @return RecursosHumanosPerson
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused the Jefatura is the person or no account
	 */
	public function assignJefatura(string $actor, string $uid, string $jefatura): array {
		$this->mustWrite($actor);
		$person = $this->visible($actor, $uid);
		$person->setJefatura($this->jefatura($person->getUid(), $jefatura));
		$entry = $this->trailEntry($person->getUid(), self::JEFATURA, $actor, ['jefatura' => $person->getJefatura()]);
		$this->atomic(function () use ($person, $entry): void {
			$this->people->update($person);
			$this->log->insert($entry);
		}, $this->db);
		$this->audit->log('Jefatura assigned in record %d', $person->getId());
		return $this->view($person);
	}

	/**
	 * «Cambiar turno»: HR sets whether the person works shifts.
	 *
	 * @return RecursosHumanosPerson
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 */
	public function changeShift(string $actor, string $uid, bool $shift): array {
		$this->mustWrite($actor);
		$person = $this->visible($actor, $uid);
		$person->setShift($shift);
		$entry = $this->trailEntry($person->getUid(), self::SHIFT, $actor, ['shift' => $shift]);
		$this->atomic(function () use ($person, $entry): void {
			$this->people->update($person);
			$this->log->insert($entry);
		}, $this->db);
		$this->audit->log('Shift changed in record %d', $person->getId());
		return $this->view($person);
	}

	/**
	 * «Nombrar subrogante»: HR names who decides in place of the Jefatura $uid for a date range.
	 *
	 * @return RecursosHumanosPerson the Jefatura's record, with its Stand-ins
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused see Deciders::name
	 */
	public function nameStandIn(string $actor, string $uid, string $standIn, string $from, string $to): array {
		$this->mustWrite($actor);
		$jefatura = $this->visible($actor, $uid);
		$this->deciders->name($actor, $jefatura, $standIn, $from, $to);
		return $this->view($jefatura);
	}

	/**
	 * «Fijar días administrativos»: HR sets a mid-year joiner's Administrative days for this year.
	 *
	 * @return RecursosHumanosPerson
	 * @throws Forbidden not an HR officer
	 * @throws DoesNotExistException no record of that account
	 * @throws Refused not a joiner whose days HR sets, already set, or out of range
	 */
	public function setAdministrativeDays(string $actor, string $uid, float $days): array {
		$this->mustWrite($actor);
		$person = $this->visible($actor, $uid);
		$this->grants->setAdministrativeDays($person, $this->regimes->of($person->getUid()), $actor, $days, $this->today());
		return $this->view($person);
	}

	/**
	 * correctBalance()'s checks and Movement of $kind, on the record its caller locked.
	 *
	 * @return Movement the correction written
	 * @throws Refused see correctBalance()
	 */
	private function correct(string $actor, Person $person, string $leaveType, int $period, float $days, string $reason, MovementKind $kind = MovementKind::Correction): Movement {
		$type = $this->rules->leaveType($leaveType);
		if ($type === null || !$type->keepsBalance()) {
			throw new Refused(self::CORRECTION_TYPE);
		}
		$openDay = $this->ledger->openDay();
		if ($period < Day::year($person->getStartDate()) || $period > Day::year($openDay)) {
			throw new Refused(sprintf(self::CORRECTION_PERIOD, Day::year($openDay)));
		}
		[$most, $range] = $type->measure() === Measure::Hours ? [self::MOST_HOURS, self::CORRECTION_HOURS] : [self::MOST_DAYS, self::CORRECTION_DAYS];
		if ($days === 0.0 || abs($days) > $most || !Measure::inHalfSteps(abs($days))) {
			throw new Refused($range);
		}
		$movement = $this->ledger->movement($person->getUid(), $type, $kind, $openDay, $days, null,
			Reason::required($reason, self::CORRECTION_REASON));
		$movement->setActor($actor);
		$this->ledger->correct($movement, $period);
		return $movement;
	}

	/** The audit log keeps a correction of a Balance, by its Movement. */
	private function corrected(Movement $movement): void {
		$this->audit->log('Balance corrected by Movement %d', $movement->getId());
	}

	private function mustWrite(string $actor): void {
		if (!$this->access->writes($actor)) {
			throw new Forbidden(self::ONLY_HR);
		}
	}

	/** @throws DoesNotExistException no record, or not the viewer's to read */
	private function visible(string $viewer, string $uid): Person {
		return $this->seen($viewer, $this->people->byUid($uid));
	}

	/**
	 * The account's record, its row locked until the transaction ends, when the viewer reads it.
	 *
	 * @throws DoesNotExistException no record, or not the viewer's to read
	 */
	private function locked(string $viewer, string $uid): Person {
		return $this->seen($viewer, $this->people->lock($uid));
	}

	/** @throws DoesNotExistException no record, or not the viewer's to read */
	private function seen(string $viewer, ?Person $person): Person {
		if ($person === null || ($person->getUid() !== $viewer && !$this->access->readsEveryone($viewer) && !$this->deciders->inTeam($viewer, $person))) {
			throw new DoesNotExistException(self::NO_PERSON);
		}
		return $person;
	}

	/** @return RecursosHumanosPerson */
	private function view(Person $person): array {
		$uid = $person->getUid();
		$lines = $this->regimes->of($uid);
		$today = $this->today();
		$movements = $this->ledger->of($uid);
		return $this->item($uid, $this->users->get($uid), $person, $lines, $today) + [
			'startDate' => $person->getStartDate(),
			'priorMonths' => $person->getPriorMonths(),
			'shift' => (bool)$person->getShift(),
			'regimes' => array_map(static fn (RegimeLine $line): array => ['regime' => $line->getRegime(), 'from' => $line->getStartsOn()], $lines),
			'trail' => array_map(fn (PersonLogEntry $entry): array => $this->trailStep($entry), $this->log->of($uid)),
			'days' => $this->days($person, $lines, $movements, $today),
			'decider' => $this->deciders->view($this->deciders->of($person)),
			'standIns' => $this->deciders->standInsOf($uid),
			'movements' => array_map($this->ledger->view(...), $movements),
		];
	}

	/**
	 * This year's Balances and Available days, as «Mis días» shows them.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 * @param list<Movement> $movements
	 * @return RecursosHumanosDays
	 */
	private function days(Person $person, array $lines, array $movements, string $today): array {
		return $this->grants->summary($person, $lines, $movements, $this->requests->inFlight($person->getUid()), $today);
	}

	/**
	 * @template T of array{uid: string, name: string}
	 * @param list<T> $items
	 * @return list<T> sorted by name, then uid
	 */
	private static function byName(array $items): array {
		usort($items, static fn (array $a, array $b): int => strcmp(Text::fold($a['name']), Text::fold($b['name'])) ?: strcmp($a['uid'], $b['uid']));
		return $items;
	}

	/**
	 * @param list<RegimeLine> $lines oldest first
	 * @return RecursosHumanosPersonItem
	 */
	private function item(string $uid, ?IUser $user, ?Person $person, array $lines, string $today): array {
		$jefatura = $person?->getJefatura();
		return [
			'uid' => $uid,
			// Without an account there is a record.
			'name' => $user?->getDisplayName() ?? (string)$person?->getName(),
			'cargos' => $user === null ? [] : $this->access->cargosOf($user),
			// Nothing for HR to set; an account still without its record misses nothing of HR's.
			'complete' => $person === null || $this->grants->missing($person, $lines, $today) === [],
			'regime' => Regime::inForce($lines, $today)?->value,
			'jefatura' => $jefatura === null ? null : $this->accounts->view($jefatura),
			'director' => $this->access->isDirector($uid),
		];
	}

	/**
	 * @param list<RegimeLine> $lines oldest first
	 * @return RecursosHumanosStaffEntry
	 */
	private function entry(string $uid, ?IUser $user, ?Person $person, array $lines, string $today): array {
		return $this->item($uid, $user, $person, $lines, $today)
			+ ['days' => $person === null ? null : $this->days($person, $lines, $this->ledger->of($uid), $today)];
	}

	/** @return RecursosHumanosTrailStep */
	private function trailStep(PersonLogEntry $entry): array {
		$detail = json_decode($entry->getDetail() ?? '', true);
		return [
			'kind' => $entry->getKind(),
			'actor' => $entry->getActor() === self::APP ? ['uid' => self::APP, 'name' => 'La app'] : $this->accounts->view($entry->getActor()),
			'at' => $entry->getAt(),
			'regime' => $detail['regime'] ?? null,
			'from' => $detail['from'] ?? null,
			'startDate' => $detail['startDate'] ?? null,
			'priorMonths' => $detail['priorMonths'] ?? null,
			'reason' => $entry->getNote(),
			'jefatura' => isset($detail['jefatura']) ? $this->accounts->view($detail['jefatura']) : null,
			'shift' => $detail['shift'] ?? null,
		];
	}

	/** The trail step that writes $line: the record's making with its first line, or a Regime change. */
	private function step(RegimeLine $line, string $kind, string $actor, ?string $reason): PersonLogEntry {
		$entry = $this->trailEntry($line->getUid(), $kind, $actor, ['regime' => $line->getRegime(), 'from' => $line->getStartsOn()]);
		$entry->setNote($reason);
		return $entry;
	}

	/**
	 * A step of the record's trail, made now by $actor.
	 *
	 * @param array<string, bool|string|int|null> $detail what the step changed
	 */
	private function trailEntry(string $uid, string $kind, string $actor, array $detail): PersonLogEntry {
		$entry = new PersonLogEntry();
		$entry->setUid($uid);
		$entry->setKind($kind);
		$entry->setActor($actor);
		$entry->setAt($this->time->getTime());
		$entry->setDetail(json_encode($detail, JSON_THROW_ON_ERROR));
		return $entry;
	}

	/**
	 * A new Regime line for the person, checked against their lines.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 * @return RegimeLine a new line, or, when dated on the start date the first line began on, that
	 *                    line with the new Regime
	 * @throws Refused a field is missing or wrong, the date is before the first line, the Regime
	 *                 is already the one in force then, or another line already starts on that date
	 */
	private function newLine(Person $person, array $lines, string $regime, string $from): RegimeLine {
		$line = $this->line($person->getUid(), $regime, $from);
		$current = Regime::inForce($lines, $line->getStartsOn())?->value;
		if ($current === null) {
			throw new Refused(self::BEFORE_FIRST);
		}
		$first = self::startsOn($lines, $person->getStartDate()) && $line->getStartsOn() === $person->getStartDate() ? $lines[0] : null;
		foreach ($lines as $known) {
			if ($known !== $first && $known->getStartsOn() === $line->getStartsOn()) {
				throw new Refused(self::SAME_DATE);
			}
		}
		if ($current === $line->getRegime()) {
			throw new Refused(self::SAME_REGIME);
		}
		if ($first === null) {
			return $line;
		}
		$replaced = clone $first;
		$replaced->setRegime($line->getRegime());
		return $replaced;
	}

	/**
	 * The Initial load changes a Regime only on a record with one Regime line.
	 *
	 * @param list<RegimeLine> $lines
	 * @throws Refused
	 */
	private static function oneLine(array $lines): void {
		if (count($lines) > 1) {
			throw new Refused(self::SEVERAL_REGIMES);
		}
	}

	/**
	 * Whether the record's first Regime line began on its start date.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 */
	private static function startsOn(array $lines, string $startDate): bool {
		return ($lines[0] ?? null)?->getStartsOn() === $startDate;
	}

	/**
	 * The lines of a record whose start date is corrected: the first one moves with it when it began
	 * on the old start date and is still the first from the new one.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 * @return list<RegimeLine> $lines, with the first one a moved copy when it moves
	 */
	private static function carried(array $lines, Person $before, Person $after): array {
		if (!self::startsOn($lines, $before->getStartDate()) || (isset($lines[1]) && $lines[1]->getStartsOn() <= $after->getStartDate())) {
			return $lines;
		}
		$lines[0] = clone $lines[0];
		$lines[0]->setStartsOn($after->getStartDate());
		return $lines;
	}

	/**
	 * @param list<RegimeLine> $lines oldest first
	 * @return list<RegimeLine> $lines with $line among them, in place of the one it replaces, oldest first
	 */
	private static function withLine(array $lines, RegimeLine $line): array {
		$lines = array_filter($lines, static fn (RegimeLine $known): bool => $line->getId() === null || $known->getId() !== $line->getId());
		$lines[] = $line;
		usort($lines, static fn (RegimeLine $a, RegimeLine $b): int => strcmp($a->getStartsOn(), $b->getStartsOn()));
		return $lines;
	}

	/**
	 * A copy of the person's record with the corrected start date, not saved.
	 *
	 * @throws Refused no day, or the start date it already has
	 */
	private function withStartDate(Person $person, string $startDate): Person {
		$day = Day::of($startDate, self::START)->format('Y-m-d');
		if ($day === $person->getStartDate()) {
			throw new Refused(self::SAME_START);
		}
		$corrected = clone $person;
		$corrected->setStartDate($day);
		return $corrected;
	}

	/**
	 * A copy of the person's record with the corrected prior public service, not saved.
	 *
	 * @throws Refused no whole number of months from 0, or the months it already has
	 */
	private function withPriorMonths(Person $person, float $priorMonths): Person {
		$months = self::months($priorMonths);
		if ($months === $person->getPriorMonths()) {
			throw new Refused(self::SAME_PRIOR);
		}
		$corrected = clone $person;
		$corrected->setPriorMonths($months);
		return $corrected;
	}

	/** @throws Refused not a whole number of months from 0 to MOST_MONTHS */
	private static function months(float $priorMonths): int {
		if ($priorMonths < 0 || floor($priorMonths) !== $priorMonths) {
			throw new Refused(self::PRIOR);
		}
		if ($priorMonths > self::MOST_MONTHS) {
			throw new Refused(sprintf(self::OVER_MOST_MONTHS, self::MOST_MONTHS));
		}
		return (int)$priorMonths;
	}

	/** @throws Refused */
	private function line(string $uid, string $regime, string $from): RegimeLine {
		$line = new RegimeLine();
		$line->setUid($uid);
		$line->setRegime((Regime::tryFrom($regime) ?? throw new Refused(self::REGIME_KIND))->value);
		$line->setStartsOn(Day::of($from, self::REGIME_FROM)->format('Y-m-d'));
		return $line;
	}

	/** @throws Refused */
	private function jefatura(string $uid, ?string $jefatura): ?string {
		if ($jefatura === null || $jefatura === '') {
			return null;
		}
		if ($jefatura === $uid) {
			throw new Refused(self::OWN_JEFATURA);
		}
		if (!$this->users->userExists($jefatura)) {
			throw new Refused(self::NO_JEFATURA);
		}
		return $jefatura;
	}

	private function today(): string {
		return Day::today($this->time);
	}
}
