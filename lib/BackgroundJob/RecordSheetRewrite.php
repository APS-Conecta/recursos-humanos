<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\BackgroundJob;

use OCA\RecursosHumanos\RecordSheet\RecordSheet;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\IAppConfig;

/**
 * Rewrites the Record sheet (recursos-humanos#20) once after the changes queued before it runs:
 * each change queues it again, and Nextcloud keeps one queued job per class, so changes in a row
 * coalesce into one rewrite.
 */
class RecordSheetRewrite extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private RecordSheet $sheet,
		private IAppConfig $config,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		// A long-running worker keeps the app config it read first: the Overview groups may have changed since.
		$this->config->clearCache();
		$this->sheet->rewrite();
	}
}
