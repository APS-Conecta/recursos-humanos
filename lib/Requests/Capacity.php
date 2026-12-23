<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

/** In what capacity a person's Requests are decided (recursos-humanos#1, Deciders). */
enum Capacity: string {
	/** A Jefatura, on the Director's Delegation. */
	case Delegation = 'delegation';
	/** A Stand-in, in place of the Jefatura and on the Director's Delegation. */
	case StandIn = 'standIn';
	/** The Director, in their own power: for a person without a Jefatura, one whose Jefatura is the Director, one whose Jefatura is absent, or anyone while no Delegation is recorded. */
	case Director = 'director';
	/** The Subdirector, in place of an absent Director: «(S)». */
	case Subdirector = 'subdirector';
	/** The Director's own Requests, decided outside the app; HR registers them with the outside document. */
	case External = 'external';

	/** How a decision reads: «Aprobó por delegación del Director/a», «como subrogante de $standsInFor». */
	public function phrase(?string $standsInFor = null): string {
		return match ($this) {
			self::Delegation => 'por delegación del Director/a',
			self::StandIn => sprintf('como subrogante de %s', (string)$standsInFor),
			self::Director => 'como Director/a',
			self::Subdirector => 'como Director/a (S)',
			self::External => 'fuera de la app',
		};
	}
}
