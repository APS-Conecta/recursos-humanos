<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Command;

use OCA\RecursosHumanos\People\People;
use OCP\AppFramework\Utility\ITimeFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ recursos_humanos:default-records [--date=YYYY-MM-DD]`: gives every enabled account without a
 * record its default one, starting that day, as the hourly job does for today.
 */
class DefaultRecords extends DayCommand {
	public function __construct(
		private People $people,
		ITimeFactory $time,
	) {
		parent::__construct($time);
	}

	protected function configure(): void {
		$this->setName('recursos_humanos:default-records')
			->setDescription('Give each enabled account without a record one with the default values')
			->dayOption('The day the records start on');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$day = $this->day($input, $output);
		if ($day === null) {
			return self::INVALID;
		}
		$output->writeln(sprintf('%d records made, starting on %s.', $this->people->giveDefaultRecords($day), $day));
		return self::SUCCESS;
	}
}
