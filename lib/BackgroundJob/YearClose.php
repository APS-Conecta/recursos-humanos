<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\BackgroundJob;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Ledger\YearClose as Closes;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * The Year close and the lapse warnings on their days (story 71): each run closes the year before
 * today unless it is closed already, and on 2 November, 1 December and 21 December sends that
 * day's lapse warnings unless they went out. Hourly, so the close lands within the hour 1 January
 * begins in Chile; a run with nothing due writes nothing.
 */
class YearClose extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private Closes $closes,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		$today = Day::today($this->time);
		$this->closes->close($today, null);
		if (in_array(substr($today, 5), Closes::WARNING_DAYS, true)) {
			$this->closes->warn($today, null);
		}
	}
}
