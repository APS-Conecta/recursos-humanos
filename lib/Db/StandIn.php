<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Stand-in (CONTEXT.md): the account that decides in place of a Jefatura for a date range, as
 * an HR officer named it. A new one is a new row; for a day, the latest named that covers it runs.
 *
 * @method string getJefatura()
 * @method void setJefatura(string $jefatura)
 * @method string getStandIn()
 * @method void setStandIn(string $standIn)
 * @method string getStartsOn()
 * @method void setStartsOn(string $startsOn)
 * @method string getEndsOn()
 * @method void setEndsOn(string $endsOn)
 * @method string getSetBy()
 * @method void setSetBy(string $setBy)
 * @method int getSetAt()
 * @method void setSetAt(int $setAt)
 */
class StandIn extends Entity {
	protected ?string $jefatura = null;
	protected ?string $standIn = null;
	/** Y-m-d, both included. */
	protected ?string $startsOn = null;
	protected ?string $endsOn = null;
	protected ?string $setBy = null;
	/** Unix time. */
	protected ?int $setAt = null;

	public function __construct() {
		$this->addType('setAt', 'integer');
	}
}
