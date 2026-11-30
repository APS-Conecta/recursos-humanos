<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Command;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Refused;
use OCP\AppFramework\Utility\ITimeFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** An occ command that runs what a background job runs today for the day its `--date` names, to recover a missed run. */
abstract class DayCommand extends Command {
	public function __construct(
		private ITimeFactory $time,
	) {
		parent::__construct();
	}

	/** Adds `--date`: $what, YYYY-MM-DD; today in Chile by default. */
	protected function dayOption(string $what): static {
		return $this->addOption('date', null, InputOption::VALUE_REQUIRED, "$what, YYYY-MM-DD; today in Chile by default");
	}

	/** The day `--date` names, or today; null, with the error written, when it is no YYYY-MM-DD day. */
	protected function day(InputInterface $input, OutputInterface $output): ?string {
		$date = $input->getOption('date');
		try {
			return is_string($date) ? Day::of($date, 'The date is a YYYY-MM-DD day.')->format('Y-m-d') : Day::today($this->time);
		} catch (Refused $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return null;
		}
	}
}
