<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Movement;
use OCA\RecursosHumanos\Db\Person;
use OCA\RecursosHumanos\Db\RegimeLine;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;

/**
 * The Recount of a person's grants (recursos-humanos#1, Modules; #18) after HR corrects their
 * start date or changes their Regime.
 *
 * - **It previews before it writes**: differences() lists, year by year and Leave type by Leave
 *   type, how many days the grants due change by, from the first period the person's Movements
 *   reach to the year Movements are written in (Ledger::openDay).
 * - **It writes with HR's reason and notifies nobody** (ADR 0001): apply() writes the grants the
 *   change makes due in that year, and every other difference as one correction Movement per
 *   year and Leave type, dated the day it is written; a Closed year's is written in that year as
 *   «Corrección de <año>» (Ledger::correct).
 *
 * @psalm-import-type RecursosHumanosRecountLine from ResponseDefinitions
 */
class Recount {
	public function __construct(
		private Grants $grants,
		private Ledger $ledger,
		private RuleBook $rules,
	) {
	}

	/**
	 * What the change from $before to $after does to the person's grants, each year's differences
	 * oldest year first, each in Leave type order; nothing is written.
	 *
	 * @param list<RegimeLine> $linesBefore oldest first
	 * @param list<RegimeLine> $linesAfter oldest first
	 * @return list<RecursosHumanosRecountLine>
	 */
	public function differences(Person $before, array $linesBefore, Person $after, array $linesAfter): array {
		$openDay = $this->ledger->openDay();
		$last = Day::year($openDay);
		$first = min([$last, ...array_map(static fn (Movement $movement): int => $movement->getPeriodYear(), $this->ledger->of($before->getUid()))]);
		$lines = [];
		for ($year = $first; $year <= $last; $year++) {
			$day = min($openDay, "$year-12-31");
			$was = $this->grants->owedBy($before, $linesBefore, $year, $day);
			$is = $this->grants->owedBy($after, $linesAfter, $year, $day);
			foreach ($this->rules->leaveTypes() as $type) {
				$days = ($is[$type->id()] ?? 0.0) - ($was[$type->id()] ?? 0.0);
				if ($days !== 0.0) {
					$lines[] = ['year' => $year, 'leaveType' => $type->id(), 'leaveTypeTitle' => $type->title(), 'measure' => $type->measure()->value,
						'days' => $days, 'closed' => $this->ledger->closed($year)];
				}
			}
		}
		return $lines;
	}

	/**
	 * Saves the change from $before to $after through $save and writes what differences() lists
	 * for it, by $actor with $reason; to be run inside the transaction that holds the person's row.
	 *
	 * @param list<RegimeLine> $linesBefore oldest first
	 * @param list<RegimeLine> $linesAfter oldest first
	 * @param callable(): void $save
	 */
	public function apply(string $actor, Person $before, array $linesBefore, Person $after, array $linesAfter, string $reason, callable $save): void {
		$openDay = $this->ledger->openDay();
		$open = Day::year($openDay);
		// The grants due before the change are written first, so the Ledger holds what the count before it says.
		$this->grants->due($before, $linesBefore, $openDay);
		$days = [];
		foreach ($this->differences($before, $linesBefore, $after, $linesAfter) as $line) {
			$days[$line['year']][$line['leaveType']] = $line['days'];
		}
		$save();
		foreach (Grants::byType($this->grants->due($after, $linesAfter, $openDay)) as $type => $granted) {
			$days[$open][$type] = ($days[$open][$type] ?? 0.0) - $granted;
		}
		foreach ($days as $year => $types) {
			foreach ($types as $type => $quantity) {
				$leaveType = $this->rules->leaveType($type);
				if ($quantity === 0.0 || $leaveType === null) {
					continue;
				}
				$movement = $this->ledger->movement($after->getUid(), $leaveType, MovementKind::Correction, $openDay, $quantity, null, $reason);
				$movement->setActor($actor);
				$this->ledger->correct($movement, $year);
			}
		}
	}
}
