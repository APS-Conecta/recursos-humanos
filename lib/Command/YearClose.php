<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Command;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Ledger\YearClose as Closes;
use OCP\AppFramework\Utility\ITimeFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ recursos_humanos:year-close [--date=YYYY-MM-DD]`: the Year close of the year before the
 * day, as the background job runs it on 1 January, to recover a missed run (story 77). A Closed
 * year is never closed twice.
 */
class YearClose extends DayCommand {
	public function __construct(
		private Closes $closes,
		ITimeFactory $time,
	) {
		parent::__construct($time);
	}

	protected function configure(): void {
		$this->setName('recursos_humanos:year-close')
			->setDescription('Close the year before a day: lapse or carry over its unused days, write the new year\'s grants, and close it')
			->dayOption('The day the close runs on');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$day = $this->day($input, $output);
		if ($day === null) {
			return self::INVALID;
		}
		$year = Day::year($day) - 1;
		$written = $this->closes->close($day, 'occ');
		$output->writeln($written === null ? sprintf('%d is already closed, or no Movement is dated in it: nothing written.', $year)
			: sprintf('%d closed: %d Movements written.', $year, $written));
		return self::SUCCESS;
	}
}
