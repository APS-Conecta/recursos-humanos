<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Listener;

use OCA\RecursosHumanos\Events\RequestEvent;
use OCA\RecursosHumanos\OutOfOffice\OutOfOffice;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Moves a person's Out-of-office at once when a change of their Request makes, moves or ends an
 * absence (recursos-humanos#123).
 *
 * @template-implements IEventListener<RequestEvent>
 */
class AbsenceChanged implements IEventListener {
	public function __construct(
		private OutOfOffice $outOfOffice,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof RequestEvent) {
			$this->outOfOffice->sync((string)$event->getWebhookSerializable()['request']['uid']);
		}
	}
}
