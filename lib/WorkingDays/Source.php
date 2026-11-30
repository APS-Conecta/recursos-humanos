<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\WorkingDays;

/** Where a Public holiday in the list came from (recursos-humanos#1, Schema). */
enum Source: string {
	/** The national list shipped with the release (seeds/holidays-<year>.json). */
	case Shipped = 'shipped';
	/** A late addition the holiday refresh read from the online list. */
	case Online = 'online';
	/** A regional or local day an HR officer added. */
	case Hr = 'hr';
}
