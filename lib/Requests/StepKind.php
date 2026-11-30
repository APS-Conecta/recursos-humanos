<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

/** What a step of a Request's trail records. */
enum StepKind: string {
	case Asked = 'asked';
	case Approved = 'approved';
	case Rejected = 'rejected';
	/** HR changed the days counted for shift staff, with its reason as the note. */
	case Adjusted = 'adjusted';
	case Registered = 'registered';
	case Withdrawn = 'withdrawn';
	case CancellationAsked = 'cancellationAsked';
	case CancellationConfirmed = 'cancellationConfirmed';
	/** The decider did not confirm the Cancellation, with its reason as the note. */
	case CancellationNotConfirmed = 'cancellationNotConfirmed';
	/** HR registered the Cancellation. */
	case CancellationRegistered = 'cancellationRegistered';
	/** The person informed an Absence notice. */
	case Informed = 'informed';
	/** Their Jefatura acknowledged the Absence notice. */
	case Acknowledged = 'acknowledged';
}
