<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

/** Where the Cancellation of an approved or Registered Request is (recursos-humanos#1, Requests). */
enum CancellationState: string {
	/** The person asked for it before the Request's dates start; its decider confirms it or not. */
	case Asked = 'asked';
	/** The decider confirmed it; HR registers it, which makes the Request Cancelled. */
	case Confirmed = 'confirmed';
	/** The decider did not confirm it, with a reason; the Request stays as it was. */
	case NotConfirmed = 'notConfirmed';
}
