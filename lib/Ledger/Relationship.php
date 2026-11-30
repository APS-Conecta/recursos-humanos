<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

/** Who died, for a bereavement: its rule gives each relationship its own days and unit (CT art. 66). */
enum Relationship: string {
	case Child = 'child';
	case Spouse = 'spouse';
	case ChildInGestation = 'childInGestation';
	case ParentOrSibling = 'parentOrSibling';

	/** How a person reads it. */
	public function title(): string {
		return match ($this) {
			self::Child => 'Hijo o hija',
			self::Spouse => 'Cónyuge o conviviente civil',
			self::ChildInGestation => 'Hijo o hija en gestación',
			self::ParentOrSibling => 'Padre, madre, hermano o hermana',
		};
	}
}
