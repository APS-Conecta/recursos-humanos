<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Movement;
use OCA\RecursosHumanos\Db\Person;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\RegimeLine;
use OCA\RecursosHumanos\Db\RegimeLineMapper;
use OCA\RecursosHumanos\Db\RuleVersion;
use OCA\RecursosHumanos\People\Regime;
use OCA\RecursosHumanos\People\Service;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Spanish;

/**
 * The yearly grants (recursos-humanos#5): the days a person under the Estatuto APS receives each
 * year, written as Movements on the day they are due, each naming its Rule version.
 *
 * - **Annual leave**, by Years of service, from the day service passes the first year, then each
 *   1 January; it rises on the day service reaches a step.
 * - **Administrative days** each 1 January. A mid-year joiner gets what the establishment rule
 *   says; while it names no number, HR sets it case by case, and the record is «Falta completar».
 * - **Training**, from 1 January or the day the person joins.
 * - **Each Local leave type** (#11), its days or hours per year, from 1 January, the day the
 *   person joins or the day it was created.
 * - **On honorarios, nothing**: a grant needs the Estatuto APS in force on its day. A person
 *   joins a year on the later of their start date and their first day under the Estatuto APS
 *   that year, so moving from honorarios to the Estatuto APS mid-year is joining mid-year
 *   (story 27).
 * - **Written once**: completing a record, the hourly job and occ all ask, and the Ledger's
 *   once-keys keep one of each. A grant ahead of the day asked about waits for its day.
 *
 * @psalm-import-type RecursosHumanosDays from ResponseDefinitions
 */
class Grants {
	/** What HR still has to set before a record is complete. */
	public const MISSING_ADMINISTRATIVE_DAYS = 'administrativeDays';

	private const ALREADY_SET = 'Los días administrativos de %d ya están fijados.';
	private const ONLY_MID_YEAR = 'Solo se fijan a mano los días administrativos de quien ingresó a mitad de año.';
	private const RANGE = 'Los días administrativos van de 0 a %s, en días enteros o medios días.';

	public function __construct(
		private Ledger $ledger,
		private RuleBook $rules,
		private PersonMapper $people,
		private RegimeLineMapper $regimes,
	) {
	}

	/**
	 * Writes the grants of $day's year that are due by $day and the person lacks.
	 *
	 * @param list<RegimeLine> $lines the person's, oldest first
	 * @return list<Movement> the grants written
	 */
	public function due(Person $person, array $lines, string $day): array {
		return array_values(array_filter($this->unwritten($person, $lines, $day),
			fn (Movement $grant): bool => $this->ledger->writeOnce($grant, self::onceKey($grant))));
	}

	/**
	 * The days of each Leave type the grants of $year due by $day add up to, whether written or
	 * not: what a Recount compares before and after a change to the person's record.
	 *
	 * @param list<RegimeLine> $lines the person's, oldest first
	 * @return array<string, float> by Leave type
	 */
	public function owedBy(Person $person, array $lines, int $year, string $day): array {
		return self::byType($this->dueBy($person, $lines, $year, $day));
	}

	/**
	 * The days of each Leave type the grants due by $day would add and the person lacks: for a
	 * later year, what its Year close will grant.
	 *
	 * @param list<RegimeLine> $lines the person's, oldest first
	 * @return array<string, float> by Leave type
	 */
	public function ahead(Person $person, array $lines, string $day): array {
		return self::byType($this->unwritten($person, $lines, $day));
	}

	/**
	 * The person's grants of $year, by once-key, as the Rule book reads now, whether written or
	 * not: what the Recount a late Rule version offers compares each written grant with
	 * (Recount::late). Empty without a record.
	 *
	 * @return array<string, Movement>
	 */
	public function owedByKey(string $uid, int $year): array {
		$person = $this->people->byUid($uid);
		if ($person === null) {
			return [];
		}
		$owed = [];
		foreach ($this->dueBy($person, $this->regimes->of($uid), $year, "$year-12-31") as $grant) {
			$owed[self::onceKey($grant)] = $grant;
		}
		return $owed;
	}

	/**
	 * @param list<Movement> $grants
	 * @return array<string, float> their days by Leave type
	 */
	public static function byType(array $grants): array {
		$days = [];
		foreach ($grants as $grant) {
			$days[$grant->getLeaveType()] = ($days[$grant->getLeaveType()] ?? 0.0) + $grant->getQuantity();
		}
		return $days;
	}

	/**
	 * The grants of $day's year due by $day, under the Estatuto APS on their day, that the
	 * person does not hold yet.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 * @return list<Movement>
	 */
	private function unwritten(Person $person, array $lines, string $day): array {
		return array_values(array_filter($this->dueBy($person, $lines, Day::year($day), $day),
			fn (Movement $grant): bool => !$this->ledger->holds($person->getUid(), self::onceKey($grant))));
	}

	/**
	 * The grants of $year due by $day, under the Estatuto APS on their day.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 * @return list<Movement>
	 */
	private function dueBy(Person $person, array $lines, int $year, string $day): array {
		return array_values(array_filter($this->owed($person, $lines, $year), static fn (Movement $grant): bool => $grant->getEffectiveOn() <= $day
			&& $grant->getQuantity() > 0 && Regime::inForce($lines, $grant->getEffectiveOn()) === Regime::EstatutoAps));
	}

	/** @return int how many grants due by $day were written, for everyone with a record */
	public function dueForEveryone(string $day): int {
		$lines = [];
		foreach ($this->regimes->all() as $line) {
			$lines[$line->getUid()][] = $line;
		}
		$written = 0;
		foreach ($this->people->all() as $person) {
			$written += count($this->due($person, $lines[$person->getUid()] ?? [], $day));
		}
		return $written;
	}

	/**
	 * What HR still has to set in the person's record: a mid-year joiner's Administrative days.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 * @return list<'administrativeDays'>
	 */
	public function missing(Person $person, array $lines, string $today): array {
		$year = Day::year($today);
		$joined = $this->joinedOn($person, $lines, $year);
		return $joined !== null && $joined > "$year-01-01" && $this->midYearDays($joined) === null
			&& Regime::inForce($lines, max($joined, $today)) === Regime::EstatutoAps
			&& !$this->ledger->holds($person->getUid(), self::key(LegalLeaveType::AdministrativeDay->value, $year))
			? [self::MISSING_ADMINISTRATIVE_DAYS] : [];
	}

	/**
	 * HR sets a mid-year joiner's Administrative days for this year: from 0 to the year's days, in
	 * whole or half days, once.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 * @throws Refused not a joiner whose days HR sets, already set, or out of range
	 */
	public function setAdministrativeDays(Person $person, array $lines, string $actor, float $days, string $today): void {
		$year = Day::year($today);
		if ($this->ledger->holds($person->getUid(), self::key(LegalLeaveType::AdministrativeDay->value, $year))) {
			throw new Refused(sprintf(self::ALREADY_SET, $year));
		}
		if ($this->missing($person, $lines, $today) === []) {
			throw new Refused(self::ONLY_MID_YEAR);
		}
		$day = max((string)$this->joinedOn($person, $lines, $year), $today);
		$most = (float)$this->rules->at(RuleBook::ADMINISTRATIVE_DAYS, $day)->value()['days'];
		if ($days < 0 || $days > $most || !Measure::inHalfSteps($days)) {
			throw new Refused(sprintf(self::RANGE, Spanish::number($most)));
		}
		$grant = $this->ledger->movement($person->getUid(), LegalLeaveType::AdministrativeDay, MovementKind::Grant, $day, $days,
			$this->rules->at(RuleBook::ADMINISTRATIVE_DAYS_MID_YEAR, $day),
			sprintf('Días administrativos %d fijados por Recursos Humanos: ingresó a mitad de año.', $year));
		$grant->setActor($actor);
		if (!$this->ledger->writeOnce($grant, self::onceKey($grant))) {
			throw new Refused(sprintf(self::ALREADY_SET, $year));
		}
	}

	/**
	 * «Mis días»: this year's Balances and Available days, the Balance of every open period, Years
	 * of service, when Annual leave starts and its next rise.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 * @param list<Movement> $movements the person's
	 * @param array<int, array<string, float>> $inFlight the days of the person's Requests in flight, by year, then by Leave type
	 * @return RecursosHumanosDays
	 */
	public function summary(Person $person, array $lines, array $movements, array $inFlight, string $today): array {
		$start = $person->getStartDate();
		$prior = $person->getPriorMonths();
		$annualLeaveFrom = $this->annualLeaveFrom($person);
		$nextRise = null;
		foreach ($this->rules->at(RuleBook::ANNUAL_LEAVE_DAYS, $today)->value()['steps'] as $step) {
			$on = Service::reached($start, $prior, $step['years'] * 12);
			if ($step['years'] > 0 && $on > $today) {
				$nextRise = ['on' => $on, 'years' => $step['years'], 'days' => (float)$step['days']];
				break;
			}
		}
		$year = Day::year($today);
		$periods = $this->ledger->open($movements, $year, $inFlight);
		return [
			'year' => $year,
			'serviceMonths' => Service::months($start, $prior, $today),
			'annualLeaveFrom' => $annualLeaveFrom > $today ? $annualLeaveFrom : null,
			'nextRise' => $nextRise,
			'balances' => array_values(array_filter($periods, static fn (array $balance): bool => $balance['period'] === $year)),
			'periods' => $periods,
			'missing' => $this->missing($person, $lines, $today),
		];
	}

	/**
	 * Every grant the person is owed in $year from the day they join it, whatever the day asked
	 * about; due() still checks the Regime on each grant's own day.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 * @return list<Movement>
	 */
	private function owed(Person $person, array $lines, int $year): array {
		$first = "$year-01-01";
		$last = "$year-12-31";
		$start = $person->getStartDate();
		$prior = $person->getPriorMonths();
		$joined = $this->joinedOn($person, $lines, $year);
		if ($joined === null || $joined > $last) {
			return [];
		}
		$owed = [];

		$from = max($joined, $this->annualLeaveFrom($person));
		if ($from <= $last) {
			$rule = $this->rules->at(RuleBook::ANNUAL_LEAVE_DAYS, $from);
			$months = Service::months($start, $prior, $from);
			$days = $this->annualLeaveDays($rule, $months);
			$owed[] = $this->ledger->movement($person->getUid(), LegalLeaveType::AnnualLeave, MovementKind::Grant, $from, $days, $rule,
				sprintf('Feriado legal %d: %s días hábiles por %s de servicio.', $year, Spanish::number($days), Service::text($months)));
			foreach ($rule->value()['steps'] as $step) {
				$on = Service::reached($start, $prior, $step['years'] * 12);
				if ($on <= $from || $on > $last) {
					continue;
				}
				$riseRule = $this->rules->at(RuleBook::ANNUAL_LEAVE_DAYS, $on);
				$after = $this->annualLeaveDays($riseRule, Service::months($start, $prior, $on));
				$before = $this->annualLeaveDays($riseRule, Service::months($start, $prior, Day::after($on, -1)));
				$owed[] = $this->ledger->movement($person->getUid(), LegalLeaveType::AnnualLeave, MovementKind::ServiceRise, $on, $after - $before, $riseRule,
					sprintf('Cumple %d años de servicio: el feriado legal %d sube a %s días hábiles.', $step['years'], $year, Spanish::number($after)));
			}
		}

		if ($joined === $first) {
			$rule = $this->rules->at(RuleBook::ADMINISTRATIVE_DAYS, $first);
			$owed[] = $this->ledger->movement($person->getUid(), LegalLeaveType::AdministrativeDay, MovementKind::Grant, $first, (float)$rule->value()['days'], $rule,
				sprintf('Días administrativos %d.', $year));
		} elseif (($days = $this->midYearDays($joined)) !== null) {
			$owed[] = $this->ledger->movement($person->getUid(), LegalLeaveType::AdministrativeDay, MovementKind::Grant, $joined, $days,
				$this->rules->at(RuleBook::ADMINISTRATIVE_DAYS_MID_YEAR, $joined), sprintf('Días administrativos %d, desde su ingreso.', $year));
		}

		$rule = $this->rules->at(RuleBook::TRAINING_DAYS, $joined);
		$owed[] = $this->ledger->movement($person->getUid(), LegalLeaveType::Training, MovementKind::Grant, $joined, (float)$rule->value()['days'], $rule,
			sprintf('Capacitación %d%s.', $year, $joined > $first ? ', desde su ingreso' : ''));

		foreach ($this->rules->localLeaveTypes() as $type) {
			$on = max($joined, $type->since());
			if ($on > $last) {
				continue;
			}
			$rule = $this->rules->at($type->rule(), $on);
			$owed[] = $this->ledger->movement($person->getUid(), $type, MovementKind::Grant, $on, (float)$rule->value()['perYear'], $rule,
				sprintf('%s %d%s.', $type->title(), $year, $on > $first ? ', desde ' . ($on === $joined ? 'su ingreso' : 'que se creó') : ''));
		}
		return $owed;
	}

	/**
	 * The day the person joins $year: the later of their start date and their first day under the
	 * Estatuto APS that year; null when they spend none of it under the Estatuto APS.
	 *
	 * @param list<RegimeLine> $lines oldest first
	 */
	private function joinedOn(Person $person, array $lines, int $year): ?string {
		$first = "$year-01-01";
		$estatuto = null;
		if (Regime::inForce($lines, $first) === Regime::EstatutoAps) {
			$estatuto = $first;
		} else {
			foreach ($lines as $line) {
				if ($line->getRegime() === Regime::EstatutoAps->value && $line->getStartsOn() > $first && $line->getStartsOn() <= "$year-12-31") {
					$estatuto = $line->getStartsOn();
					break;
				}
			}
		}
		return $estatuto === null ? null : max($person->getStartDate(), $estatuto);
	}

	/** The day Annual leave starts: when service passes the rule's months, never before the start date. */
	public function annualLeaveFrom(Person $person): string {
		$start = $person->getStartDate();
		$months = (int)$this->rules->at(RuleBook::ANNUAL_LEAVE_ELIGIBILITY, $start)->value()['months'];
		return max($start, Day::after(Service::reached($start, $person->getPriorMonths(), $months)));
	}

	/** The Annual leave days of a year for $months of service: the highest step reached. */
	private function annualLeaveDays(RuleVersion $rule, int $months): float {
		$days = 0.0;
		foreach ($rule->value()['steps'] as $step) {
			if ($months >= $step['years'] * 12) {
				$days = (float)$step['days'];
			}
		}
		return $days;
	}

	/** A mid-year joiner's Administrative days by the establishment rule on the day they join; null when HR sets them. */
	private function midYearDays(string $joined): ?float {
		$days = $this->rules->at(RuleBook::ADMINISTRATIVE_DAYS_MID_YEAR, $joined)->value()['days'];
		return $days === null ? null : (float)$days;
	}

	/** A grant's once-key: one grant of a Leave type per year, one service rise per day. */
	private static function onceKey(Movement $grant): string {
		$type = $grant->getLeaveType();
		return $grant->getKind() === MovementKind::ServiceRise->value
			? self::key($type, $grant->getPeriodYear(), MovementKind::ServiceRise, $grant->getEffectiveOn())
			: self::key($type, $grant->getPeriodYear());
	}

	private static function key(string $type, int $year, MovementKind $kind = MovementKind::Grant, ?string $day = null): string {
		return implode(':', array_filter([$type, (string)$year, $kind->value, $day]));
	}
}
