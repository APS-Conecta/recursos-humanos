<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Year close run (recursos-humanos#1, Schema): a year's Year close, or a day's lapse warnings,
 * with when and by what it ran.
 *
 * @method string getKind()
 * @method void setKind(string $kind)
 * @method string getRunOn()
 * @method void setRunOn(string $runOn)
 * @method int getRanAt()
 * @method void setRanAt(int $ranAt)
 * @method ?string getRanBy()
 * @method void setRanBy(?string $ranBy)
 */
class YearCloseRun extends Entity {
	/** A Year close; its day is the 31 December it closes. */
	public const CLOSE = 'close';
	/** The lapse warnings; its day is the one they went out on. */
	public const LAPSE_WARNING = 'lapseWarning';

	protected ?string $kind = null;
	/** Y-m-d. */
	protected ?string $runOn = null;
	/** Unix time. */
	protected ?int $ranAt = null;
	protected ?string $ranBy = null;

	public function __construct() {
		$this->addType('ranAt', 'integer');
	}
}
