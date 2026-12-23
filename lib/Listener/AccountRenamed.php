<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Listener;

use OCA\RecursosHumanos\Db\PersonMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserChangedEvent;

/**
 * The record's name follows its account's display name, so that a deleted account's record keeps
 * the last one.
 *
 * @template-implements IEventListener<UserChangedEvent>
 */
class AccountRenamed implements IEventListener {
	public function __construct(
		private PersonMapper $people,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserChangedEvent || $event->getFeature() !== 'displayName') {
			return;
		}
		$person = $this->people->byUid($event->getUser()->getUID());
		if ($person !== null) {
			$person->setName((string)$event->getValue());
			$this->people->update($person);
		}
	}
}
