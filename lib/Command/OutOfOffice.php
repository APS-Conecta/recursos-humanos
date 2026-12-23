<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Command;

use OCA\RecursosHumanos\OutOfOffice\OutOfOffice as Writer;
use OCP\AppFramework\Utility\ITimeFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ recursos_humanos:out-of-office [--date=YYYY-MM-DD]`: brings every Out-of-office up to a
 * day, as the hourly job does for today, to recover a missed run (recursos-humanos#123).
 */
class OutOfOffice extends DayCommand {
	public function __construct(
		private Writer $outOfOffice,
		ITimeFactory $time,
	) {
		parent::__construct($time);
	}

	protected function configure(): void {
		$this->setName('recursos_humanos:out-of-office')
			->setDescription('Keep each person\'s out-of-office on their current or next absence')
			->dayOption('The day');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$day = $this->day($input, $output);
		if ($day === null) {
			return self::INVALID;
		}
		$output->writeln(sprintf('%d out-of-office changed on %s.', $this->outOfOffice->syncAll($day), $day));
		return self::SUCCESS;
	}
}
