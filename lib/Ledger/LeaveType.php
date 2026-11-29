<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use OCA\RecursosHumanos\RuleBook\RuleBook;

/** The Legal leave types (CONTEXT.md): the first three keep a Balance; the others are counted from their rule alone. */
enum LeaveType: string {
	case AnnualLeave = 'annualLeave';
	case AdministrativeDay = 'administrativeDay';
	case Training = 'training';
	case UnpaidLeave = 'unpaidLeave';
	case Marriage = 'marriage';
	case Bereavement = 'bereavement';
	case Birth = 'birth';

	/** How a person reads it. */
	public function title(): string {
		return match ($this) {
			self::AnnualLeave => 'Feriado legal',
			self::AdministrativeDay => 'Días administrativos',
			self::Training => 'Capacitación',
			self::UnpaidLeave => 'Sin goce de remuneraciones',
			self::Marriage => 'Matrimonio o unión civil',
			self::Bereavement => 'Fallecimiento',
			self::Birth => 'Nacimiento',
		};
	}

	/** Whether its days come off a Balance that its yearly grant fills (ADR 0001). */
	public function keepsBalance(): bool {
		return match ($this) {
			self::AnnualLeave, self::AdministrativeDay, self::Training => true,
			default => false,
		};
	}

	/** Whether its rule sets how many days it lasts, so the app finds its last day from the first. */
	public function fixedLength(): bool {
		return match ($this) {
			self::Marriage, self::Bereavement, self::Birth => true,
			default => false,
		};
	}

	/**
	 * The rules a Request of this type is counted with (ADR 0002): the one that grants it and
	 * says its unit, and any its submission is checked against.
	 *
	 * @return list<string>
	 */
	public function countedWith(): array {
		return match ($this) {
			self::AnnualLeave => [RuleBook::ANNUAL_LEAVE_DAYS, RuleBook::ANNUAL_LEAVE_ELIGIBILITY],
			default => [$this->rule()],
		};
	}

	/** The rule that grants it or sets its days, whose value also says how its days count. */
	public function rule(): string {
		return match ($this) {
			self::AnnualLeave => RuleBook::ANNUAL_LEAVE_DAYS,
			self::AdministrativeDay => RuleBook::ADMINISTRATIVE_DAYS,
			self::Training => RuleBook::TRAINING_DAYS,
			self::UnpaidLeave => RuleBook::UNPAID_LEAVE_DAYS,
			self::Marriage => RuleBook::MARRIAGE_DAYS,
			self::Bereavement => RuleBook::BEREAVEMENT_DAYS,
			self::Birth => RuleBook::BIRTH_DAYS,
		};
	}
}
