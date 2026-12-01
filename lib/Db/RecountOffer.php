<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Recount offer (recursos-humanos#47; ADR 0002): the Recount from the earliest date of the
 * Rule versions loaded after their date, open until HR confirms or dismisses it.
 *
 * @method string getStartsOn()
 * @method void setStartsOn(string $startsOn)
 * @method string getVersions()
 * @method void setVersions(string $versions)
 * @method string getState()
 * @method void setState(string $state)
 * @method ?string getReason()
 * @method void setReason(?string $reason)
 * @method ?string getSettledBy()
 * @method void setSettledBy(?string $settledBy)
 * @method ?int getSettledAt()
 * @method void setSettledAt(?int $settledAt)
 */
class RecountOffer extends Entity {
	public const OPEN = 'open';
	public const CONFIRMED = 'confirmed';
	public const DISMISSED = 'dismissed';

	/** Y-m-d: the earliest date of the Rule versions it covers. */
	protected ?string $startsOn = null;
	/** JSON: list<array{rule: string, version: int, loadedAt: int, lastMovementId: int}>, each with the last Movement written when it loaded. */
	protected ?string $versions = null;
	protected ?string $state = null;
	/** HR's reason, once settled. */
	protected ?string $reason = null;
	protected ?string $settledBy = null;
	/** Unix time. */
	protected ?int $settledAt = null;

	public function __construct() {
		$this->addType('settledAt', 'integer');
	}

	/** @return list<array{rule: string, version: int, loadedAt: int, lastMovementId: int}> the Rule versions it covers, as they were loaded */
	public function covered(): array {
		return json_decode((string)$this->versions, true, flags: JSON_THROW_ON_ERROR);
	}
}
