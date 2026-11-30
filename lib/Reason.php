<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos;

/** The reason a person writes for a rejection, a correction or a change: required, and at most LENGTH characters. */
final class Reason {
	/** A reason's length. */
	public const LENGTH = 1000;

	private const LONG = 'El motivo va en a lo más 1000 caracteres.';

	/**
	 * The reason, trimmed.
	 *
	 * @throws Refused none ($missing), or longer than LENGTH
	 */
	public static function required(?string $reason, string $missing): string {
		$reason = trim((string)$reason);
		if ($reason === '') {
			throw new Refused($missing);
		}
		if (mb_strlen($reason) > self::LENGTH) {
			throw new Refused(self::LONG);
		}
		return $reason;
	}
}
