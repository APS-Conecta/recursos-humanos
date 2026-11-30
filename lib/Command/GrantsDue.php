<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Command;

use OCA\RecursosHumanos\Ledger\Grants;
use OCP\AppFramework\Utility\ITimeFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ recursos_humanos:grants [--date=YYYY-MM-DD]`: writes the grants due by a day, as the hourly
 * job does for today, to recover a missed run (recursos-humanos#1, YearClose). A grant already
 * written is never written twice.
 */
class GrantsDue extends DayCommand {
	public function __construct(
		private Grants $grants,
		ITimeFactory $time,
	) {
		parent::__construct($time);
	}

	protected function configure(): void {
		$this->setName('recursos_humanos:grants')
			->setDescription('Write the yearly grants due by a day: Annual leave, its service rises, Administrative days and Training')
			->dayOption('The day');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$day = $this->day($input, $output);
		if ($day === null) {
			return self::INVALID;
		}
		$output->writeln(sprintf('%d grants written, due by %s.', $this->grants->dueForEveryone($day), $day));
		return self::SUCCESS;
	}
}
