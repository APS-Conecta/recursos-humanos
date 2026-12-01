<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Events;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IWebhookCompatibleEvent;

/**
 * A Movement written (recursos-humanos#1, Nextcloud integration), typed so that Nextcloud's
 * webhooks app forwards it to outside systems as {movement: …}, which Events::movement() writes.
 */
class MovementWritten extends Event implements IWebhookCompatibleEvent {
	/** @param array<string, mixed> $movement */
	public function __construct(
		private array $movement,
	) {
		parent::__construct();
	}

	/** @return array{movement: array<string, mixed>} */
	public function getWebhookSerializable(): array {
		return ['movement' => $this->movement];
	}
}
