<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\BackgroundJob;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\People\People;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Gives every enabled account still without a record its default one, such as an account created
 * while the app was off or one enabled again (recursos-humanos#114). Hourly.
 */
class DefaultRecords extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private People $people,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		$this->people->giveDefaultRecords(Day::today($this->time));
	}
}
