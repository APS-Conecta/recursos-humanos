<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\MovementMapper;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\RequestMapper;
use OCA\RecursosHumanos\Db\YearCloseRun;
use OCA\RecursosHumanos\Db\YearCloseRunMapper;
use OCA\RecursosHumanos\Requests\Notices;
use OCA\RecursosHumanos\Requests\RequestKind;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\Requests\RequestState;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * YearClose (recursos-humanos#1, Modules; stories 5, 71, 77): the Movements the app writes on its
 * own when a year ends, and the warnings about the days that will lapse.
 *
 * - **The close of a year** writes, per person, a line for each open period of a Leave type that
 *   has days left (`Ledger::open`), dated that year's 31 December: the lapse of the unused days of
 *   Administrative days, Training and a Local leave type that lapses; and of Annual leave, unless
 *   the person's Accumulation of that year is Registered. A period that is kept gets a closing
 *   line and the carry-over line on the new year's 1 January, so its days stay in its own period
 *   and the new year's Movements hold them (ADR 0001). Annual leave keeps no more periods than
 *   its Accumulation rule allows, the new year's among them: an older period lapses. A Local leave
 *   type that does not lapse carries every period over. The days the person's Requests in flight
 *   of that year hold are carried over in their period too, so the registration of such a Request
 *   after the close takes them from it. Then it writes the new year's grants
 *   (`Grants::dueForEveryone`), and the year is a Closed year.
 * - **Once per year**: a Closed year is not closed again, and of two closes at the same moment
 *   only one writes.
 * - **Only a year the app kept**: a year with no Movement dated in it is not closed, so the first
 *   run after an install never lapses the previous period an Initial load set.
 * - **The lapse warnings** go out on 2 November, 1 December and 21 December, once per day, to each
 *   person whose close of that year would lapse days, naming them.
 */
class YearClose {
	use TTransactional;

	/** The days the lapse warnings go out, as MM-DD (recursos-humanos#1, Parameters). */
	public const WARNING_DAYS = ['11-02', '12-01', '12-21'];

	private const LAPSE = 'Cierre de %d: vencen %s de %s sin usar.';
	private const CLOSING = 'Cierre de %d: %s de %s pasan a %d.';
	private const CARRIED = 'Desde el cierre de %d: %s de %s.';

	public function __construct(
		private Ledger $ledger,
		private Grants $grants,
		private RuleBook $rules,
		private PersonMapper $people,
		private RequestMapper $requests,
		private Requests $requestService,
		private MovementMapper $movements,
		private YearCloseRunMapper $runs,
		private Notices $notices,
		private IDBConnection $db,
		private ITimeFactory $time,
	) {
	}

	/**
	 * The Year close of the year before $day's, then the grants due by $day.
	 *
	 * @param string|null $by what runs it: 'occ', or null for the background job
	 * @return int|null how many Movements it wrote; null when that year is closed already or no
	 *                  Movement is dated in it
	 */
	public function close(string $day, ?string $by): ?int {
		$year = Day::year($day) - 1;
		if ($this->ledger->closed($year) || !$this->movements->datedIn($year)) {
			return null;
		}
		try {
			$written = $this->atomic(function () use ($year, $by): int {
				$written = 0;
				foreach ($this->people->all() as $person) {
					foreach ($this->lines($person->getUid(), $year) as $line) {
						$written += $this->writeLine($person->getUid(), $year, $line);
					}
				}
				// Last, so the lines above are written while the year is still open; a second close
				// at the same moment fails here and writes nothing.
				$this->runs->insert($this->run(YearCloseRun::CLOSE, "$year-12-31", $by));
				return $written;
			}, $this->db);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return null;
		}
		return $written + $this->grants->dueForEveryone($day);
	}

	/**
	 * The lapse warnings of $day: each person whose close of $day's year would lapse days hears
	 * which.
	 *
	 * @param string|null $by what runs it: 'occ', or null for the background job
	 * @return int|null how many people it warned; null when $day's warnings went out already
	 */
	public function warn(string $day, ?string $by): ?int {
		try {
			$this->runs->insert($this->run(YearCloseRun::LAPSE_WARNING, $day, $by));
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return null;
		}
		$year = Day::year($day);
		$warned = 0;
		foreach ($this->people->all() as $person) {
			$lapsing = array_values(array_filter($this->lines($person->getUid(), $year), static fn (array $line): bool => !$line['carried']));
			if ($lapsing !== []) {
				$this->notices->lapses($person->getUid(), $day, $year, array_map(static fn (array $line): array => [
					'leaveType' => $line['type']->id(), 'period' => $line['period'], 'days' => $line['days'], 'unit' => $line['unit']], $lapsing));
				$warned++;
			}
		}
		return $warned;
	}

	/**
	 * What the close of $year does with each of the person's open periods that has days left:
	 * lapses its days, or carries them over.
	 *
	 * @return list<array{type: LeaveType, period: int, days: float, unit: string, carried: bool}>
	 */
	private function lines(string $uid, int $year): array {
		$accumulated = $this->accumulated($uid, $year);
		$lines = [];
		foreach ($this->ledger->open($this->ledger->of($uid), $year, $this->requestService->inFlight($uid)) as $balance) {
			$type = $this->rules->leaveType($balance['leaveType']);
			if ($type === null || $balance['period'] > $year || $balance['balance'] <= 0) {
				continue;
			}
			$carried = match (true) {
				$type === LegalLeaveType::AnnualLeave => $accumulated && $this->ledger->accumulationKeeps($balance['period'], $year),
				$type instanceof LocalLeaveType => !$type->lapses(),
				default => false,
			};
			// The days the person's Requests in flight hold are kept, so a registration after the close takes them from this period.
			$kept = $carried ? $balance['balance'] : min($balance['balance'], $balance['balance'] - $balance['available']);
			foreach ([[$balance['balance'] - $kept, false], [$kept, true]] as [$days, $carries]) {
				if ($days > 0) {
					$lines[] = ['type' => $type, 'period' => $balance['period'], 'days' => $days, 'unit' => $balance['unit'], 'carried' => $carries];
				}
			}
		}
		return $lines;
	}

	/** Whether the person's Accumulation of $year's Annual leave is Registered. */
	private function accumulated(string $uid, int $year): bool {
		foreach ($this->requests->of($uid) as $request) {
			// The row lock makes a registration being saved finish first, so its state is read after it.
			if ($request->getKind() === RequestKind::Accumulation->value && Day::year($request->getEndsOn()) === $year
				&& $this->requests->lock($request->getId())?->getState() === RequestState::Registered->value) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Writes one line of the close of $year in its period: the lapse, or the closing line and the
	 * carry-over line.
	 *
	 * @param array{type: LeaveType, period: int, days: float, unit: string, carried: bool} $line
	 * @return int how many Movements it wrote
	 */
	private function writeLine(string $uid, int $year, array $line): int {
		$type = $line['type'];
		$last = "$year-12-31";
		$rule = $this->rules->at($type === LegalLeaveType::AnnualLeave ? RuleBook::ANNUAL_LEAVE_ACCUMULATION : $type->rule(), $last);
		$days = Spanish::quantity($line['days'], $type->measure(), Unit::from($line['unit']));
		$balance = sprintf('%s %d', $type->title(), $line['period']);
		$written = [$this->ledger->movement($uid, $type, MovementKind::YearClose, $last, -$line['days'], $rule,
			$line['carried'] ? sprintf(self::CLOSING, $year, $days, $balance, $year + 1) : sprintf(self::LAPSE, $year, $days, $balance))];
		if ($line['carried']) {
			$written[] = $this->ledger->movement($uid, $type, MovementKind::YearClose, ($year + 1) . '-01-01', $line['days'], $rule, sprintf(self::CARRIED, $year, $days, $balance));
		}
		foreach ($written as $movement) {
			$movement->setPeriodYear($line['period']);
			$this->ledger->write($movement);
		}
		return count($written);
	}

	private function run(string $kind, string $day, ?string $by): YearCloseRun {
		$run = new YearCloseRun();
		$run->setKind($kind);
		$run->setRunOn($day);
		$run->setRanAt($this->time->getTime());
		$run->setRanBy($by);
		return $run;
	}
}
