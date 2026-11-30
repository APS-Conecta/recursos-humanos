<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos;

use DateTimeImmutable;
use DateTimeZone;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * A day as the API takes and answers it: YYYY-MM-DD, a calendar day with no time. It is read
 * in UTC, so stepping a day at a time never meets a clock change (Chile's falls at midnight).
 */
final class Day {
	/** The establishment's day, as the Year close reads it (recursos-humanos#1, Limits). */
	private const ZONE = 'America/Santiago';
	/** A range's refusals. */
	public const FROM = 'Elige la fecha de inicio.';
	private const TO = 'Elige la fecha de término.';
	private const BACKWARDS = 'La fecha de término es anterior a la de inicio.';

	/** Today in the establishment, YYYY-MM-DD. */
	public static function today(ITimeFactory $time): string {
		return $time->getDateTime('now', new DateTimeZone(self::ZONE))->format('Y-m-d');
	}

	/** The year a YYYY-MM-DD day falls in. */
	public static function year(string $day): int {
		return (int)substr($day, 0, 4);
	}

	/** The day after a YYYY-MM-DD day, or $count days later. */
	public static function after(string $day, int $count = 1): string {
		return (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify("$count day")->format('Y-m-d');
	}

	/**
	 * The typed day, or $refusal when it is not a real YYYY-MM-DD day.
	 *
	 * @throws Refused
	 */
	public static function of(string $typed, string $refusal): DateTimeImmutable {
		$day = DateTimeImmutable::createFromFormat('!Y-m-d', $typed, new DateTimeZone('UTC'));
		if ($day === false || $day->format('Y-m-d') !== $typed) {
			throw new Refused($refusal);
		}
		return $day;
	}

	/**
	 * The typed range's first and last day, both real YYYY-MM-DD days in order.
	 *
	 * @return array{DateTimeImmutable, DateTimeImmutable}
	 * @throws Refused
	 */
	public static function range(string $from, string $to): array {
		$first = self::of($from, self::FROM);
		$last = self::of($to, self::TO);
		if ($last < $first) {
			throw new Refused(self::BACKWARDS);
		}
		return [$first, $last];
	}
}
