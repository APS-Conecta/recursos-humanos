<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

/** What a Leave type's quantities are (recursos-humanos#1, Ledger): days, in half-day steps, or hours. */
enum Measure: string {
	case Days = 'days';
	case Hours = 'hours';

	/** Whether a quantity is whole or a half: days in half-day steps, hours in half hours. */
	public static function inHalfSteps(float $quantity): bool {
		return fmod($quantity * 2, 1.0) === 0.0;
	}
}
