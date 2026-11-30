<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

/** Where a Request is in its lifecycle (recursos-humanos#1, Requests); its Cancellation's own steps are a CancellationState. */
enum RequestState: string {
	/** Waiting for its decider. */
	case Pending = 'pending';
	/** Approved, waiting for HR to register it; only then does it change a Balance. */
	case Approved = 'approved';
	/** Rejected with a written reason. */
	case Rejected = 'rejected';
	/** Registered by HR: its use Movements changed the Balance, and it has its folio; a Sick leave is Registered as HR records it, with neither. */
	case Registered = 'registered';
	/** Withdrawn by the person before a decision: it leaves no Movement. */
	case Withdrawn = 'withdrawn';
	/** Its Cancellation is Registered: a Registered Request's days came back by cancellation Movements. */
	case Cancelled = 'cancelled';
	/** An Absence notice a person on honorarios informed, waiting for their Jefatura to acknowledge it. */
	case Informed = 'informed';
	/** An Absence notice its Jefatura acknowledged. */
	case Acknowledged = 'acknowledged';

	/** Whether its days still come off Available (CONTEXT.md): waiting, or approved but not registered. */
	public function inFlight(): bool {
		return $this === self::Pending || $this === self::Approved;
	}

	/** Whether the person is away on its days: approved, Registered, or an informed or acknowledged Absence notice. */
	public function away(): bool {
		return $this === self::Approved || $this === self::Registered || $this === self::Informed || $this === self::Acknowledged;
	}
}
