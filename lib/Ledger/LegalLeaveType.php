<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use OCA\RecursosHumanos\RuleBook\RuleBook;

/** The Legal leave types (CONTEXT.md): the first three keep a Balance; the others are counted from their rule alone. */
enum LegalLeaveType: string implements LeaveType {
	case AnnualLeave = 'annualLeave';
	case AdministrativeDay = 'administrativeDay';
	case Training = 'training';
	case UnpaidLeave = 'unpaidLeave';
	case Marriage = 'marriage';
	case Bereavement = 'bereavement';
	case Birth = 'birth';

	public function id(): string {
		return $this->value;
	}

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

	public function keepsBalance(): bool {
		return match ($this) {
			self::AnnualLeave, self::AdministrativeDay, self::Training => true,
			default => false,
		};
	}

	public function fixedLength(): bool {
		return match ($this) {
			self::Marriage, self::Bereavement, self::Birth => true,
			default => false,
		};
	}

	public function countedWith(): array {
		return match ($this) {
			self::AnnualLeave => [RuleBook::ANNUAL_LEAVE_DAYS, RuleBook::ANNUAL_LEAVE_ELIGIBILITY, RuleBook::ANNUAL_LEAVE_BLOCK],
			default => [$this->rule()],
		};
	}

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

	/** A Legal leave type counts in days. */
	public function measure(): Measure {
		return Measure::Days;
	}

	/** A Legal leave type is always decided. */
	public function needsApproval(): bool {
		return true;
	}
}
