<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Events;

use OCA\RecursosHumanos\Db\Movement;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\Request;
use OCA\RecursosHumanos\Ledger\Absence;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * The app's events (recursos-humanos#1, Nextcloud integration; story 83): what each one carries to
 * an outside system through Nextcloud's webhooks app. A Request's: its id, the person's RUT, its
 * kind, Leave type, dates, days, state and Cancellation; a Sick leave's Leave type is «Ausente»,
 * with its dates and no days, as everyone but its person and HR reads it. A Movement's: its id,
 * the person's RUT, Leave type, period, date, kind, quantity and Request, never its reason.
 */
class Events {
	public function __construct(
		private IEventDispatcher $dispatcher,
		private PersonMapper $people,
		private RuleBook $rules,
	) {
	}

	/** @param class-string<RequestEvent> $event the change the Request went through */
	public function request(string $event, Request $request): void {
		$type = $this->rules->leaveType($request->getLeaveType());
		$carried = [
			'id' => $request->getId(),
			'rut' => $this->rut($request->getUid()),
			'kind' => $request->getKind(),
			'leaveType' => $request->getLeaveType(),
			'leaveTypeTitle' => $type?->title(),
			'from' => $request->getStartsOn(),
			'to' => $request->getEndsOn(),
			'measure' => $type?->measure()->value,
			'days' => $request->getDays(),
			'adjustedDays' => $request->getAdjustedDays(),
			'state' => $request->getState(),
			'cancellation' => $request->getCancellation(),
		];
		if ($type === Absence::SickLeave) {
			$carried = array_replace($carried, ['leaveType' => Requests::ABSENT, 'leaveTypeTitle' => Requests::ABSENT_TITLE,
				'measure' => null, 'days' => null, 'adjustedDays' => null]);
		}
		$this->dispatcher->dispatchTyped(new $event($carried));
	}

	public function movement(Movement $movement): void {
		$this->dispatcher->dispatchTyped(new MovementWritten([
			'id' => $movement->getId(),
			'rut' => $this->rut($movement->getUid()),
			'leaveType' => $movement->getLeaveType(),
			'leaveTypeTitle' => $this->rules->leaveType($movement->getLeaveType())?->title(),
			'period' => $movement->getPeriodYear(),
			'date' => $movement->getEffectiveOn(),
			'kind' => $movement->getKind(),
			'quantity' => $movement->getQuantity(),
			'request' => $movement->getRequestId(),
		]));
	}

	private function rut(string $uid): ?string {
		return $this->people->byUid($uid)?->getRut();
	}
}
