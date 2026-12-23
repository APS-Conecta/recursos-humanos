<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Listener;

use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\People\People;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserCreatedEvent;

/**
 * A new account has its default record at once (recursos-humanos#114).
 *
 * @template-implements IEventListener<UserCreatedEvent>
 */
class AccountCreated implements IEventListener {
	public function __construct(
		private People $people,
		private ITimeFactory $time,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserCreatedEvent) {
			$this->people->giveDefaultRecord($event->getUser(), Day::today($this->time));
		}
	}
}
