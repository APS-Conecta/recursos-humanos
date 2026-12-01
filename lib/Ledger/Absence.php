<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use OCA\RecursosHumanos\RuleBook\RuleBook;

/**
 * The absences that keep no Balance and that nobody decides (recursos-humanos#12): an Absence
 * notice, which a person on honorarios informs and their Jefatura acknowledges, and a Sick leave,
 * which HR records by its dates alone.
 */
enum Absence: string implements LeaveType {
	case Notice = 'absenceNotice';
	case SickLeave = 'sickLeave';

	/** A Sick leave's title to everyone but its person and HR, and every absence's in the Absences calendar. */
	public const ABSENT_TITLE = 'Ausente';

	public function id(): string {
		return $this->value;
	}

	public function title(): string {
		return match ($this) {
			self::Notice => 'Aviso de ausencia',
			self::SickLeave => 'Licencia médica',
		};
	}

	public function keepsBalance(): bool {
		return false;
	}

	public function fixedLength(): bool {
		return false;
	}

	public function countedWith(): array {
		return [$this->rule()];
	}

	public function rule(): string {
		return match ($this) {
			self::Notice => RuleBook::ABSENCE_NOTICE,
			self::SickLeave => RuleBook::SICK_LEAVE_DAYS,
		};
	}

	public function measure(): Measure {
		return Measure::Days;
	}

	public function needsApproval(): bool {
		return false;
	}
}
