<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Movement;
use OCA\RecursosHumanos\Db\Person;
use OCA\RecursosHumanos\Db\RegimeLine;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;

/**
 * The Recount of a person's grants (recursos-humanos#1, Modules; #18) after HR corrects their
 * start date or prior public service, or changes their Regime.
 *
 * - **It previews before it writes**: differences() lists, year by year and Leave type by Leave
 *   type, how many days the grants due change by, from the first period the person's Movements
 *   reach to the year Movements are written in (Ledger::openDay).
 * - **It writes with HR's reason and notifies nobody** (ADR 0001): apply() writes the grants the
 *   change makes due in that year, and every other difference as one correction Movement per
 *   year and Leave type, dated the day it is written; a Closed year's is written in that year as
 *   «Corrección de <año>» (Ledger::correct).
 * - **A late Rule version** (#47; ADR 0002): late() counts what Rule versions loaded after their
 *   date change from that date, outside the Closed years, for the Recount offer HR confirms or
 *   dismisses (RecountOffers); write() writes it as apply() writes its differences.
 *
 * @psalm-import-type RecursosHumanosRecountLine from ResponseDefinitions
 */
class Recount {
	public function __construct(
		private Grants $grants,
		private Ledger $ledger,
		private RuleBook $rules,
		private Requests $requests,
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
		$days = [];
		for ($year = $first; $year <= $last; $year++) {
			$day = min($openDay, "$year-12-31");
			$was = $this->grants->owedBy($before, $linesBefore, $year, $day);
			$is = $this->grants->owedBy($after, $linesAfter, $year, $day);
			foreach ($this->rules->leaveTypes() as $type) {
				$days[$year][$type->id()] = ($is[$type->id()] ?? 0.0) - ($was[$type->id()] ?? 0.0);
			}
		}
		return $this->lines($days);
	}

	/**
	 * The differences that are not zero, as the Recount shows them.
	 *
	 * @param array<int, array<string, float>> $days by year, then Leave type
	 * @return list<RecursosHumanosRecountLine> oldest year first, each in Leave type order
	 */
	public function lines(array $days): array {
		ksort($days);
		$lines = [];
		foreach ($days as $year => $types) {
			foreach ($this->rules->leaveTypes() as $type) {
				$quantity = $types[$type->id()] ?? 0.0;
				if ($quantity !== 0.0) {
					$lines[] = ['year' => $year, 'leaveType' => $type->id(), 'leaveTypeTitle' => $type->title(), 'measure' => $type->measure()->value,
						'days' => $quantity, 'closed' => $this->ledger->closed($year)];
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
		$this->write($actor, $after->getUid(), $days, $reason);
	}

	/**
	 * Writes each difference as one correction Movement of the person's per year and Leave type,
	 * by $actor with $reason, dated the day it is written (Ledger::correct).
	 *
	 * @param array<int, array<string, float>> $days by year, then Leave type
	 */
	public function write(string $actor, string $uid, array $days, string $reason): void {
		foreach ($days as $year => $types) {
			foreach ($types as $type => $quantity) {
				$leaveType = $this->rules->leaveType($type);
				if ($quantity === 0.0 || $leaveType === null) {
					continue;
				}
				$movement = $this->ledger->movement($uid, $leaveType, MovementKind::Correction, $this->ledger->openDay(), $quantity, null, $reason);
				$movement->setActor($actor);
				$this->ledger->correct($movement, $year);
			}
		}
	}

	/**
	 * What the late Rule versions $late change from $from (#47; ADR 0002), person by person: each
	 * grant, service rise and Registered Request dated on or after $from, outside the Closed
	 * years, is counted as the Rule book reads now and as if the versions of $late that loaded
	 * after its Movement was written were never loaded; the difference is what the Balance gains.
	 * Nothing is written.
	 *
	 * @param list<array{rule: string, version: int, lastMovementId: int, ...}> $late each with the last Movement written when it loaded
	 * @return array<string, array<int, array<string, float>>> by uid, then year, then Leave type
	 */
	public function late(string $from, array $late): array {
		$grants = [];
		$uses = [];
		foreach ($this->ledger->countedFrom($from) as $movement) {
			// A Movement written after a Rule version loaded is counted by it already.
			$hidden = array_values(array_filter($late, static fn (array $version): bool => $movement->getId() <= $version['lastMovementId']));
			if ($hidden === []) {
				continue;
			}
			if ($movement->getKind() === MovementKind::Use->value) {
				$uses[(int)$movement->getRequestId()] = [$movement, $hidden];
			} else {
				$grants[$movement->getUid()][$movement->getPeriodYear()][] = [$movement, $hidden];
			}
		}
		$days = [];
		foreach ($grants as $uid => $years) {
			foreach ($years as $year => $written) {
				$is = $this->grants->owedByKey($uid, $year);
				$was = [];
				foreach ($written as [$grant, $hidden]) {
					$set = json_encode($hidden, JSON_THROW_ON_ERROR);
					$was[$set] ??= $this->rules->without($hidden, fn (): array => $this->grants->owedByKey($uid, $year));
					$key = (string)$grant->getOnceKey();
					$type = $grant->getLeaveType();
					$days[$uid][$year][$type] = ($days[$uid][$year][$type] ?? 0.0) + (($is[$key] ?? null)?->getQuantity() ?? 0.0) - (($was[$set][$key] ?? null)?->getQuantity() ?? 0.0);
				}
			}
		}
		foreach ($uses as $id => [$use, $hidden]) {
			$is = $this->requests->countedNow($id);
			$was = $this->rules->without($hidden, fn (): ?array => $this->requests->countedNow($id));
			if ($is === null || $was === null) {
				continue;
			}
			$uid = $use->getUid();
			$type = $use->getLeaveType();
			// A use takes days: each one more counted now is one less in the Balance.
			foreach (array_keys($was + $is) as $year) {
				if (!$this->ledger->closed($year)) {
					$days[$uid][$year][$type] = ($days[$uid][$year][$type] ?? 0.0) + ($was[$year] ?? 0.0) - ($is[$year] ?? 0.0);
				}
			}
		}
		return $days;
	}
}
