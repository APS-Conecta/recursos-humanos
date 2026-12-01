<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Events;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IWebhookCompatibleEvent;

/**
 * A change of a Request's state (recursos-humanos#1, Nextcloud integration), typed so that
 * Nextcloud's webhooks app forwards it to outside systems as {request: …}, which Events::request()
 * writes.
 */
abstract class RequestEvent extends Event implements IWebhookCompatibleEvent {
	/** @param array<string, mixed> $request */
	public function __construct(
		private array $request,
	) {
		parent::__construct();
	}

	/** @return array{request: array<string, mixed>} */
	public function getWebhookSerializable(): array {
		return ['request' => $this->request];
	}
}
