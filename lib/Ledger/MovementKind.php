<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

/** What a Movement is (recursos-humanos#1, Schema). */
enum MovementKind: string {
	/** The year's days of a Leave type. */
	case Grant = 'grant';
	/** Annual leave rising on the day Years of service reach a step. */
	case ServiceRise = 'serviceRise';
	/** A Registered Request's days, taken from one year's Balance. */
	case Use = 'use';
	/** A Registered Cancellation's days, given back to the Balance a use took them from. */
	case Cancellation = 'cancellation';
	/** A Registered Request's days the Public holiday list changed: given back when a new holiday covers one, taken again when one is removed. */
	case HolidayReturn = 'holidayReturn';
	/** The Initial load's line that brings a Balance to the one HR typed for the day the record was loaded. */
	case InitialLoad = 'initialLoad';
	/** A Year close's line: the lapse of a period's unused days, or their carry-over into the new year. */
	case YearClose = 'yearClose';
	/** HR's line that corrects a Balance, by hand or through a Recount, with the reason HR wrote. */
	case Correction = 'correction';

	/** What a person reads. */
	public function label(): string {
		return match ($this) {
			self::Grant => 'Concesión anual',
			self::ServiceRise => 'Concesión por años de servicio',
			self::Use => 'Uso',
			self::Cancellation => 'Anulación',
			self::HolidayReturn => 'Devolución por feriado',
			self::InitialLoad => 'Carga inicial',
			self::YearClose => 'Cierre de año',
			self::Correction => 'Corrección',
		};
	}
}
