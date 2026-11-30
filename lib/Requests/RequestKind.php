<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

/** What a Request asks for (recursos-humanos#9). */
enum RequestKind: string {
	/** Days of a Leave type, over its range. */
	case Leave = 'leave';
	/** Accumulation: carrying the year's unused Annual leave into the next year; it takes no days. */
	case Accumulation = 'accumulation';
}
