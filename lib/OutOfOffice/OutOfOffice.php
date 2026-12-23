<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\OutOfOffice;

use OCA\DAV\Db\Absence;
use OCA\DAV\Service\AbsenceService;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\OutOfOfficeMapper;
use OCA\RecursosHumanos\Db\Request;
use OCA\RecursosHumanos\Db\RequestMapper;
use OCA\RecursosHumanos\Db\StandInMapper;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\Requests\RequestKind;
use OCA\RecursosHumanos\Requests\RequestState;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCA\RecursosHumanos\WorkingDays\WorkingDays;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\User\IAvailabilityCoordinator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The Out-of-office (CONTEXT.md) of each person's current or next absence (recursos-humanos#123):
 * «Ausente», never the Leave type or a reason. Nextcloud keeps one per person, so the app changes
 * or clears only the one still equal to what it wrote; the person's own stays until it has ended.
 *
 * It writes through the dav app's AbsenceService, which is no public interface: a Nextcloud
 * upgrade may break it, and tests/seam/OutOfOfficeTest.php catches that.
 */
class OutOfOffice {
	use TTransactional;

	private const STATUS = 'Ausente';
	private const MESSAGE = 'Ausente hasta el %s.';
	private const STATES = [RequestState::Approved->value, RequestState::Registered->value, RequestState::Acknowledged->value];

	public function __construct(
		private RequestMapper $requests,
		private StandInMapper $standIns,
		private OutOfOfficeMapper $written,
		private WorkingDays $workingDays,
		private AbsenceService $absences,
		private IAvailabilityCoordinator $availability,
		private Accounts $accounts,
		private IUserManager $users,
		private ITimeFactory $time,
		private IDBConnection $db,
		private LoggerInterface $logger,
	) {
	}

	/** Brings every person's Out-of-office up to $today; returns how many changed. */
	public function syncAll(string $today): int {
		$uids = $this->written->uids();
		foreach ($this->requests->inStates(self::STATES) as $request) {
			if ($request->getEndsOn() >= $today) {
				$uids[] = $request->getUid();
			}
		}
		return count(array_filter(array_unique($uids), fn (string $uid): bool => $this->sync($uid, $today)));
	}

	/**
	 * Brings the person's Out-of-office up to $today, today by default; true when it changed. A
	 * failure is logged and left to the hourly job, so that it never fails the change that led here.
	 */
	public function sync(string $uid, ?string $today = null): bool {
		try {
			return $this->atomic(fn (): bool => $this->write($uid, $today ?? Day::today($this->time)), $this->db);
		} catch (Throwable $e) {
			// The class alone: a message may name the person.
			$this->logger->error('Recursos Humanos: an out-of-office was not written: ' . $e::class, ['app' => 'recursos_humanos']);
			return false;
		}
	}

	private function write(string $uid, string $today): bool {
		$user = $this->users->get($uid);
		if ($user === null) {
			return false;
		}
		$written = $this->written->written($uid);
		$current = $this->absences->getAbsence($uid);
		$ours = $current !== null && $written !== null && self::is($current, $written);
		$running = $current !== null && $current->getLastDay() >= $today;
		if ($running && !$ours) {
			$this->written->forget($uid);
			return false;
		}

		$span = $this->span($uid, $today);
		if ($span === null) {
			$this->written->forget($uid);
			if (!$running) {
				return false;
			}
			$this->absences->clearAbsence($user);
		} else {
			[$first, $last] = $span;
			$replacement = $this->standIns->on($uid, max($first, $today))?->getStandIn();
			if ($ours && $written === [$first, $last, $replacement]) {
				return false;
			}
			$this->absences->createOrUpdateAbsence($user, $first, $last, self::STATUS, self::message($last),
				$replacement, $replacement === null ? null : $this->accounts->name($replacement));
			$this->written->remember($uid, $first, $last, $replacement);
		}
		$this->availability->clearCache($uid);
		return true;
	}

	private static function message(string $last): string {
		return sprintf(self::MESSAGE, Spanish::day($last));
	}

	/** @param array{string, string, ?string} $written */
	private static function is(Absence $current, array $written): bool {
		[$first, $last, $replacement] = $written;
		// The dav app reads back no replacement as an empty string.
		return [$current->getFirstDay(), $current->getLastDay(), $current->getStatus(), $current->getMessage(), $current->getReplacementUserId() ?: null]
			=== [$first, $last, self::STATUS, self::message($last), $replacement];
	}

	/**
	 * The first and last day of the person's current or next absence on $today, absences with only
	 * non-working days between them read as one; null when none is left.
	 *
	 * @return array{string, string}|null
	 */
	private function span(string $uid, string $today): ?array {
		$absences = array_filter($this->requests->of($uid), static fn (Request $request): bool => $request->getKind() === RequestKind::Leave->value
			&& in_array($request->getState(), self::STATES, true));
		usort($absences, static fn (Request $a, Request $b): int => strcmp($a->getStartsOn(), $b->getStartsOn()));
		$first = $last = null;
		foreach ($absences as $absence) {
			if ($last !== null && $this->follows($last, $absence->getStartsOn())) {
				$last = max($last, $absence->getEndsOn());
				continue;
			}
			if ($last !== null && $last >= $today) {
				break;
			}
			[$first, $last] = [$absence->getStartsOn(), $absence->getEndsOn()];
		}
		return $last !== null && $last >= $today ? [$first, $last] : null;
	}

	/** Whether an absence starting on $next reads as one with the absence ending on $last: no working day lies between. */
	private function follows(string $last, string $next): bool {
		$from = Day::after($last);
		if ($next <= $from) {
			return true;
		}
		try {
			return $this->workingDays->count($from, Day::after($next, -1), Unit::Habiles->value)['days'] === 0.0;
		} catch (Refused) {
			// A year with no Public holiday list: its working days are unknown, so the two stay apart.
			return false;
		}
	}
}
