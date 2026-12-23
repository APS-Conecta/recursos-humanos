<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Reminders;

use DateTimeImmutable;
use DateTimeZone;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\Request;
use OCA\RecursosHumanos\Db\RequestMapper;
use OCA\RecursosHumanos\Db\RequestStepMapper;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\Requests\CancellationState;
use OCA\RecursosHumanos\Requests\Capacity;
use OCA\RecursosHumanos\Requests\Deciders;
use OCA\RecursosHumanos\Requests\Notices;
use OCA\RecursosHumanos\Requests\RequestState;
use OCA\RecursosHumanos\Requests\StepKind;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCA\RecursosHumanos\WorkingDays\WorkingDays;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

/**
 * The Reminders of waiting Requests (recursos-humanos#121): one to the decider of a Request
 * undecided for 2 working days, one to the HR officers for a Request waiting 2 working days to be
 * Registered (approved, or the Director's own). Each goes out once per Request and kind.
 */
class Reminders {
	use TTransactional;

	private const WORKING_DAYS = 2;

	public function __construct(
		private RequestMapper $requests,
		private RequestStepMapper $steps,
		private PersonMapper $people,
		private Deciders $deciders,
		private Access $access,
		private WorkingDays $workingDays,
		private Notices $notices,
		private Accounts $accounts,
		private IDBConnection $db,
	) {
	}

	/** Sends the Reminders due on $today; returns how many Requests were reminded. */
	public function send(string $today): int {
		$sent = 0;
		foreach ($this->requests->inStates([RequestState::Pending->value, RequestState::Approved->value]) as $waiting) {
			$sent += $this->atomic(fn (): int => $this->remind($waiting->getId(), $today), $this->db);
		}
		return $sent;
	}

	/** Reminds of the Request when it is due on $today; the row lock keeps a decision or a registration out until then. */
	private function remind(int $id, string $today): int {
		$request = $this->requests->lock($id);
		$state = RequestState::tryFrom((string)$request?->getState());
		// A confirmed Cancellation leaves the Request nothing to be Registered.
		if ($request === null || $state?->inFlight() !== true || $request->getCancellation() === CancellationState::Confirmed->value) {
			return 0;
		}
		$since = $this->since($request);
		try {
			$due = $this->workingDays->end(Day::after($since), self::WORKING_DAYS, Unit::Habiles->value);
		} catch (Refused) {
			// The count enters a year with no Public holiday list: skipped unmarked until the list loads.
			return 0;
		}
		if ($today < $due) {
			return 0;
		}

		$kind = Notices::REMIND_REGISTER;
		$decider = null;
		if ($state === RequestState::Pending) {
			$person = $this->people->byUid($request->getUid());
			$decider = $person === null ? null : $this->deciders->of($person);
		}
		if ($decider !== null && $decider->capacity !== Capacity::External) {
			$kind = Notices::REMIND_DECIDE;
			$to = $decider->uids;
		} else {
			$to = $this->access->hrOfficers();
		}
		// With nobody to tell, nothing is marked: whoever comes later hears of it.
		if ($to === [] || !$this->requests->remind($id, $kind)) {
			return 0;
		}
		$this->notices->remind($request, $kind, $to, $this->accounts->name($request->getUid()), $since);
		return 1;
	}

	/** The day the Request began to wait: its approval, or its ask when nothing approved it. */
	private function since(Request $request): string {
		$trail = $this->steps->of([$request->getId()])[$request->getId()];
		$began = $trail[0];
		foreach ($trail as $step) {
			if ($step->getKind() === StepKind::Approved->value) {
				$began = $step;
			}
		}
		return (new DateTimeImmutable('@' . $began->getAt()))->setTimezone(new DateTimeZone(Day::ZONE))->format('Y-m-d');
	}
}
