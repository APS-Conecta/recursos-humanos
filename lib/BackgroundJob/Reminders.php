<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\BackgroundJob;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Reminders\Reminders as Sender;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Sends the Reminders due today (recursos-humanos#121). Hourly, so one reaches its reader within
 * the hour its day begins; a Reminder already sent is never sent again.
 */
class Reminders extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private Sender $reminders,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		$this->reminders->send(Day::today($this->time));
	}
}
