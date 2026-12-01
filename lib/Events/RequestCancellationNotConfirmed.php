<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Events;

/** Its decider did not confirm the asked Cancellation, which leaves the Request as it was. */
class RequestCancellationNotConfirmed extends RequestEvent {
}
