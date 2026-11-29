<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

/** What a step of a Request's trail records; later tickets add withdrawal and cancellation. */
enum StepKind: string {
	case Asked = 'asked';
	case Approved = 'approved';
	case Rejected = 'rejected';
	/** HR changed the days counted for shift staff, with its reason as the note. */
	case Adjusted = 'adjusted';
	case Registered = 'registered';
}
