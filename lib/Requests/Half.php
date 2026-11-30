<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

/** The half of the day a half-day Request takes (recursos-humanos#9); it counts 0,5. */
enum Half: string {
	case Morning = 'morning';
	case Afternoon = 'afternoon';
}
