<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Command;

use OCA\RecursosHumanos\Reminders\Reminders as Sender;
use OCP\AppFramework\Utility\ITimeFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ recursos_humanos:reminders [--date=YYYY-MM-DD]`: sends the Reminders due on a day, as the
 * hourly job does for today, to recover a missed run (recursos-humanos#121). A Reminder goes out
 * once.
 */
class Reminders extends DayCommand {
	public function __construct(
		private Sender $reminders,
		ITimeFactory $time,
	) {
		parent::__construct($time);
	}

	protected function configure(): void {
		$this->setName('recursos_humanos:reminders')
			->setDescription('Remind of the Requests that have waited 2 working days to be decided or Registered')
			->dayOption('The day');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$day = $this->day($input, $output);
		if ($day === null) {
			return self::INVALID;
		}
		$output->writeln(sprintf('%d Requests reminded on %s.', $this->reminders->send($day), $day));
		return self::SUCCESS;
	}
}
