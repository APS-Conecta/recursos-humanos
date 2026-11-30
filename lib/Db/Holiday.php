<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Public holiday (CONTEXT.md) the list gained after the release: from the holiday refresh, or
 * a regional or local one HR added. A removed one keeps its row.
 *
 * @method string getHolidayOn()
 * @method void setHolidayOn(string $holidayOn)
 * @method ?string getActiveOn()
 * @method void setActiveOn(?string $activeOn)
 * @method string getName()
 * @method void setName(string $name)
 * @method string getScope()
 * @method void setScope(string $scope)
 * @method string getSource()
 * @method void setSource(string $source)
 * @method ?string getAddedBy()
 * @method void setAddedBy(?string $addedBy)
 * @method int getAddedAt()
 * @method void setAddedAt(int $addedAt)
 * @method ?string getRemovedBy()
 * @method void setRemovedBy(?string $removedBy)
 * @method ?int getRemovedAt()
 * @method void setRemovedAt(?int $removedAt)
 */
class Holiday extends Entity {
	/** Y-m-d. */
	protected ?string $holidayOn = null;
	/** The day while it is in the list; null once removed. */
	protected ?string $activeOn = null;
	protected ?string $name = null;
	protected ?string $scope = null;
	protected ?string $source = null;
	protected ?string $addedBy = null;
	/** Unix time. */
	protected ?int $addedAt = null;
	protected ?string $removedBy = null;
	/** Unix time. */
	protected ?int $removedAt = null;

	public function __construct() {
		$this->addType('addedAt', 'integer');
		$this->addType('removedAt', 'integer');
	}
}
