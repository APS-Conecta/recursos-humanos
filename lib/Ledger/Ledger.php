<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\BackgroundJob\RecordSheetRewrite;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Movement;
use OCA\RecursosHumanos\Db\MovementMapper;
use OCA\RecursosHumanos\Db\RuleVersion;
use OCA\RecursosHumanos\Db\YearCloseRunMapper;
use OCA\RecursosHumanos\Events\Events;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;

/**
 * Ledger (recursos-humanos#1, Modules; ADR 0001): the Movements, and the Balances that are their
 * sum per person, Leave type and period, never stored.
 *
 * - **A Movement is only ever added**: none is edited or deleted.
 * - **A once-only Movement** (a year's grant, a service rise) carries its key, and the database
 *   refuses a second one for the person, so two runs at the same moment cannot both write it.
 * - **A Closed year receives no Movements** (ADR 0001): a once-only Movement dated in one is not
 *   written, and any other is written as a correction in the year after the last Closed year.
 * - **Each Movement written queues the Record sheet's rewrite** (RecordSheetRewrite), so the
 *   grants and Year closes the background jobs and occ write reach it too.
 *
 * @psalm-import-type RecursosHumanosBalance from ResponseDefinitions
 * @psalm-import-type RecursosHumanosMovement from ResponseDefinitions
 */
class Ledger {
	/** @var array<string, array<string, true>> who holds each once-key, as read so far */
	private array $holders = [];

	public function __construct(
		private MovementMapper $movements,
		private RuleBook $rules,
		private Accounts $accounts,
		private YearCloseRunMapper $closes,
		private ITimeFactory $time,
		private IJobList $jobs,
		private Events $events,
	) {
	}

	/** Writes $movement unless its person already holds $onceKey or it is dated in a Closed year; true when written. */
	public function writeOnce(Movement $movement, string $onceKey): bool {
		$uid = $movement->getUid();
		if ($this->holds($uid, $onceKey) || $this->closed(Day::year($movement->getEffectiveOn()))) {
			return false;
		}
		$movement->setOnceKey($onceKey);
		try {
			$this->movements->insert($movement);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return false;
		}
		$this->holders[$onceKey][$uid] = true;
		$this->written($movement);
		return true;
	}

	/**
	 * Writes a Movement that may repeat, such as a Registered Request's use. One dated in a Closed
	 * year is written as one Movement in the year after the last Closed year (ADR 0001): dated
	 * today, or that year's 1 January while today is still in a Closed year, its reason headed
	 * «Corrección de <año>»; in its own period while that period is open in that year, as a Year
	 * close's carry-over line keeps it, otherwise in that year's period.
	 */
	public function write(Movement $movement): void {
		$year = Day::year($movement->getEffectiveOn());
		if ($this->closed($year)) {
			$day = $this->openDay();
			$movement->setEffectiveOn($day);
			$open = array_filter($this->open($this->of($movement->getUid()), Day::year($day), []),
				static fn (array $balance): bool => $balance['leaveType'] === $movement->getLeaveType() && $balance['period'] === $movement->getPeriodYear());
			if ($open === []) {
				$movement->setPeriodYear(Day::year($day));
			}
			$movement->setReason(sprintf('Corrección de %d: %s', $year, $movement->getReason()));
		}
		$this->movements->insert($movement);
		$this->written($movement);
	}

	/** After each Movement written: the Record sheet's rewrite is queued, and MovementWritten tells whoever listens. */
	private function written(Movement $movement): void {
		$this->jobs->add(RecordSheetRewrite::class);
		$this->events->movement($movement);
	}

	/**
	 * Writes a correction of the person's Balance in $period, dated the day it is written; one of
	 * a Closed year as write() writes a Movement dated in it.
	 */
	public function correct(Movement $movement, int $period): void {
		$movement->setEffectiveOn($this->closed($period) ? "$period-12-31" : $this->openDay());
		$movement->setPeriodYear($period);
		$this->write($movement);
	}

	/** The day a Movement is written on: today, or the 1 January after the last Closed year while today is still in one. */
	public function openDay(): string {
		return max(Day::today($this->time), ((int)$this->closes->lastClosed() + 1) . '-01-01');
	}

	/** Whether $year is a Closed year: it or a later year had its Year close. */
	public function closed(int $year): bool {
		$closed = $this->closes->lastClosed();
		return $closed !== null && $year <= $closed;
	}

	/** A new Movement of the person's, by the Rule version it applies (none for an Initial load's), not yet written. */
	public function movement(string $uid, LeaveType $type, MovementKind $kind, string $day, float $quantity, ?RuleVersion $rule, string $reason): Movement {
		$movement = new Movement();
		$movement->setUid($uid);
		$movement->setLeaveType($type->id());
		$movement->setPeriodYear(Day::year($day));
		$movement->setEffectiveOn($day);
		$movement->setKind($kind->value);
		$movement->setQuantity($quantity);
		$movement->setReason($reason);
		$movement->setRuleId($rule?->getRuleId());
		$movement->setRuleVersion($rule?->getVersion());
		return $movement;
	}

	/** Whether the person has the once-only Movement $onceKey; one query per key for everyone. */
	public function holds(string $uid, string $onceKey): bool {
		$this->holders[$onceKey] ??= array_fill_keys($this->movements->holders($onceKey), true);
		return isset($this->holders[$onceKey][$uid]);
	}

	/**
	 * @return list<Movement> everyone's grants, service rises and uses dated on or after $day,
	 *                        outside the Closed years, oldest first: what a Rule version may have
	 *                        counted
	 */
	public function countedFrom(string $day): array {
		return array_values(array_filter($this->movements->from($day, [MovementKind::Grant->value, MovementKind::ServiceRise->value, MovementKind::Use->value]),
			fn (Movement $movement): bool => !$this->closed(Day::year($movement->getEffectiveOn()))));
	}

	/** @return list<Movement> the person's Movements, newest first */
	public function of(string $uid): array {
		return $this->movements->of($uid);
	}

	/**
	 * The person's Balance of each Leave type in $period: the sum of its Movements, and of those
	 * that granted the days or hours, in its measure and the unit its rule counts in that year;
	 * and what is Available, the Balance minus the days or hours of the Requests in flight
	 * (CONTEXT.md).
	 *
	 * @param list<Movement> $movements the person's
	 * @param array<string, float> $inFlight the days of the person's Requests in flight in $period, by Leave type
	 * @return list<RecursosHumanosBalance>
	 */
	public function balances(array $movements, int $period, array $inFlight = []): array {
		$balances = [];
		foreach (array_filter($this->rules->leaveTypes(), static fn (LeaveType $type): bool => $type->keepsBalance()) as $type) {
			$balances[$type->id()] = ['leaveType' => $type->id(), 'leaveTypeTitle' => $type->title(), 'measure' => $type->measure()->value, 'period' => $period,
				'unit' => $this->unit($type, "$period-01-01")->value, 'halves' => $this->halves($type, "$period-01-01"), 'balance' => 0.0, 'granted' => 0.0, 'available' => 0.0];
		}
		foreach ($movements as $movement) {
			if ($movement->getPeriodYear() !== $period || !isset($balances[$movement->getLeaveType()])) {
				continue;
			}
			$balances[$movement->getLeaveType()]['balance'] += $movement->getQuantity();
			if (in_array($movement->getKind(), [MovementKind::Grant->value, MovementKind::ServiceRise->value], true)) {
				$balances[$movement->getLeaveType()]['granted'] += $movement->getQuantity();
			}
		}
		foreach ($balances as $type => $balance) {
			$balances[$type]['available'] = $balance['balance'] - ($inFlight[$type] ?? 0.0);
		}
		return array_values($balances);
	}

	/**
	 * The person's Balance of every open period in $year, oldest first: the Balance of an earlier
	 * year a Movement dated in $year or later reached (the previous period's Annual leave an Initial
	 * load set), each Leave type's Balance of $year, and the Balance of a later year a Movement
	 * already reached.
	 *
	 * @param list<Movement> $movements the person's
	 * @param array<int, array<string, float>> $inFlight the days of the person's Requests in flight, by year, then by Leave type
	 * @return list<RecursosHumanosBalance>
	 */
	public function open(array $movements, int $year, array $inFlight): array {
		$reached = [$year => null];
		foreach ($movements as $movement) {
			$period = $movement->getPeriodYear();
			if ($period > $year || ($period < $year && Day::year($movement->getEffectiveOn()) >= $year)) {
				$reached[$period][$movement->getLeaveType()] = true;
			}
		}
		ksort($reached);
		$open = [];
		foreach ($reached as $period => $types) {
			foreach ($this->balances($movements, $period, $inFlight[$period] ?? []) as $balance) {
				if ($types === null || isset($types[$balance['leaveType']])) {
					$open[] = $balance;
				}
			}
		}
		return $open;
	}

	/**
	 * The person's open periods of $type before $year that have days left, oldest first: what a
	 * Year close carried over or an Initial load set, which $year's Requests take first.
	 *
	 * @param list<Movement> $movements the person's
	 * @return list<RecursosHumanosBalance>
	 */
	public function carried(array $movements, LeaveType $type, int $year): array {
		return array_values(array_filter($this->open($movements, $year, []),
			static fn (array $balance): bool => $balance['leaveType'] === $type->id() && $balance['period'] < $year && $balance['balance'] > 0));
	}

	/**
	 * Whether the close of $year keeps the Annual leave of $period when the person's Accumulation
	 * of $year is Registered: no more periods than its Accumulation rule allows, the new year's
	 * among them.
	 */
	public function accumulationKeeps(int $period, int $year): bool {
		return $period > $year + 1 - $this->accumulationPeriods($year);
	}

	/** How many periods of Annual leave an Accumulation of $year keeps, as its Accumulation rule says. */
	public function accumulationPeriods(int $year): int {
		return (int)$this->rules->at(RuleBook::ANNUAL_LEAVE_ACCUMULATION, "$year-12-31")->value()['periods'];
	}

	/**
	 * The person's Balance of one Leave type in $period, as balances() gives it.
	 *
	 * @param list<Movement> $movements the person's
	 * @param array<string, float> $inFlight the days of the person's Requests in flight in $period, by Leave type
	 * @return RecursosHumanosBalance
	 */
	public function balance(array $movements, int $period, LeaveType $type, array $inFlight = []): array {
		return array_column($this->balances($movements, $period, $inFlight), null, 'leaveType')[$type->id()];
	}

	/** The unit a Leave type's days count in on $day, as its rule says; a bereavement's, by the relationship. */
	public function unit(LeaveType $type, string $day, ?Relationship $relationship = null): Unit {
		return Unit::from($this->terms($type, $day, $relationship)['unit']);
	}

	/**
	 * Whether a Leave type's days may be taken by halves on $day, as the Rule version in force
	 * says: a Local leave type's own halfDays, a Legal one's place in the halfDays rule's list.
	 */
	public function halves(LeaveType $type, string $day): bool {
		return $type instanceof LocalLeaveType
			? $this->rules->at($type->rule(), $day)->value()['halfDays'] === true
			: in_array($type->id(), $this->rules->at(RuleBook::HALF_DAYS, $day)->value()['leaveTypes'], true);
	}

	/**
	 * What the Rule version in force on $day says of a Leave type: its unit, and its days when it
	 * sets them; a bereavement's, the line of the relationship.
	 *
	 * @return array{unit: string, days?: int|null, noticeDays?: int}
	 */
	public function terms(LeaveType $type, string $day, ?Relationship $relationship = null): array {
		$value = $this->rules->at($type->rule(), $day)->value();
		return $relationship === null ? $value : $value['relationships'][$relationship->value];
	}

	/** @return RecursosHumanosMovement */
	public function view(Movement $movement): array {
		$actor = $movement->getActor();
		$rule = $movement->getRuleId();
		return [
			'id' => $movement->getId(),
			'leaveType' => $movement->getLeaveType(),
			'leaveTypeTitle' => $this->rules->leaveType($movement->getLeaveType())?->title() ?? $movement->getLeaveType(),
			'period' => $movement->getPeriodYear(),
			'date' => $movement->getEffectiveOn(),
			'kind' => $movement->getKind(),
			'quantity' => $movement->getQuantity(),
			'actor' => $actor === null ? null : $this->accounts->view($actor),
			'reason' => $movement->getReason(),
			'request' => $movement->getRequestId(),
			'ruleVersion' => $rule === null ? null : [
				'rule' => $rule,
				'version' => (int)$movement->getRuleVersion(),
				'title' => $this->rules->title($rule, (int)$movement->getRuleVersion()),
			],
		];
	}
}
