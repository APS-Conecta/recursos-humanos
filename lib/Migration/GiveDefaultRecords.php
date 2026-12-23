<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Migration;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\People\People;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Gives every enabled account without a record its default one on install and on upgrade
 * (recursos-humanos#114); after LoadRuleVersions, whose versions the grants count with.
 */
class GiveDefaultRecords implements IRepairStep {
	public function __construct(
		private People $people,
		private ITimeFactory $time,
	) {
	}

	public function getName(): string {
		return 'Recursos Humanos: give every enabled account its record';
	}

	public function run(IOutput $output): void {
		$output->info(sprintf('Recursos Humanos: %d default records', $this->people->giveDefaultRecords(Day::today($this->time))));
	}
}
