<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Command;

use OCA\RecursosHumanos\Ledger\YearClose;
use OCP\AppFramework\Utility\ITimeFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ recursos_humanos:lapse-warnings [--date=YYYY-MM-DD]`: the lapse warnings of a day, as the
 * background job sends them on 2 November, 1 December and 21 December, to recover a missed run
 * (story 77). A day's warnings go out once.
 */
class LapseWarnings extends DayCommand {
	public function __construct(
		private YearClose $closes,
		ITimeFactory $time,
	) {
		parent::__construct($time);
	}

	protected function configure(): void {
		$this->setName('recursos_humanos:lapse-warnings')
			->setDescription('Warn each person whose unused days lapse at the Year close of a day\'s year')
			->dayOption('The day the warnings go out on');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$day = $this->day($input, $output);
		if ($day === null) {
			return self::INVALID;
		}
		$warned = $this->closes->warn($day, 'occ');
		$output->writeln($warned === null ? sprintf('The warnings of %s already went out: nobody warned again.', $day)
			: sprintf('%d people warned on %s.', $warned, $day));
		return self::SUCCESS;
	}
}
