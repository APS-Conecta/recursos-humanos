<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\BackgroundJob;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\OutOfOffice\OutOfOffice as Writer;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Keeps each person's Out-of-office on their current or next absence (recursos-humanos#123).
 * Hourly, so what no change of the app moved is caught within the hour.
 */
class OutOfOffice extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private Writer $outOfOffice,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		$this->outOfOffice->syncAll(Day::today($this->time));
	}
}
