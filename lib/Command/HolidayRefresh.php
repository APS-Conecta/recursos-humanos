<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Command;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\WorkingDays\PublicHolidays;
use OCP\AppFramework\Utility\ITimeFactory;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ recursos_humanos:holidays [--year=YYYY]`: the holiday refresh at once, to pull a late
 * addition to the national list (story 78), with the holiday Recount of each day it adds. One
 * call to the online list per run.
 */
class HolidayRefresh extends Command {
	public function __construct(
		private PublicHolidays $holidays,
		private ITimeFactory $time,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('recursos_humanos:holidays')
			->setDescription('Refresh the national Public holiday list of a year from the online list, and recount the Requests each new day covers')
			->addOption('year', null, InputOption::VALUE_REQUIRED, 'The year, YYYY; this year in Chile by default');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$year = $input->getOption('year');
		if (is_string($year) && preg_match('/^\d{4}$/', $year) !== 1) {
			$output->writeln('<error>The year is a YYYY year.</error>');
			return self::INVALID;
		}
		$year = is_string($year) ? (int)$year : Day::year(Day::today($this->time));
		try {
			$output->writeln(sprintf('%d Public holidays added to %d.', $this->holidays->refresh($year), $year));
		} catch (RuntimeException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return self::FAILURE;
		}
		return self::SUCCESS;
	}
}
