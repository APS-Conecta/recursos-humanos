<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Nextcloud's audit log (recursos-humanos#1, Audit; story 79): one line per decision,
 * registration, correction, Recount, Stand-in, Delegation and settings change, which Nextcloud's
 * admin_audit app writes to audit.log with the account that acted. A line names the action and
 * the ids it acted on, never a name, a RUT or a reason.
 */
class Audit {
	private const LINE = 'Recursos Humanos: ';

	public function __construct(
		private IEventDispatcher $dispatcher,
	) {
	}

	/** One line: $action, whose placeholders take $ids in order. */
	public function log(string $action, int|string ...$ids): void {
		$this->dispatcher->dispatchTyped(new CriticalActionPerformedEvent(self::LINE . $action, $ids));
	}
}
