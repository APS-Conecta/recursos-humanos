<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\BackgroundJob;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\WorkingDays\PublicHolidays;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The holiday refresh on its days (recursos-humanos#1, Limits; PublicHolidays::due): hourly, so
 * its first run follows the install within the hour; a run that is not due reads nothing. A
 * failed read is logged, and HR sees its warning in «Ajustes».
 */
class HolidayRefresh extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private PublicHolidays $holidays,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		$year = $this->holidays->due(Day::today($this->time));
		if ($year === null) {
			return;
		}
		try {
			$this->holidays->refresh($year);
		} catch (RuntimeException $e) {
			$this->logger->warning($e->getMessage(), ['app' => 'recursos_humanos']);
		}
	}
}
