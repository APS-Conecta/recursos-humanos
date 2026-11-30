<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\WorkingDays;

/** Where a Public holiday is kept (recursos-humanos#1, Schema). */
enum Scope: string {
	/** The whole country: the shipped list and the online list. */
	case National = 'national';
	/** The establishment's region, added by HR. */
	case Regional = 'regional';
	/** The establishment's commune, added by HR. */
	case Local = 'local';
}
