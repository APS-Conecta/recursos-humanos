<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

/** What a Leave type's quantities are (recursos-humanos#1, Ledger): days, in half-day steps, or hours. */
enum Measure: string {
	case Days = 'days';
	case Hours = 'hours';
}
