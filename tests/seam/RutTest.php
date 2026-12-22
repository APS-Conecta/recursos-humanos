<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * The RUTs the seam suite hands to its accounts (recursos-humanos#109): the app refuses a RUT that
 * belongs to another person, so no two accounts of a run may draw the same one.
 */
class RutTest extends SeamTestCase {
	public function testTheSeamNeverDrawsTheSameRutTwice(): void {
		$ruts = [];
		for ($i = 0; $i < 100_000; $i++) {
			$ruts[] = self::rut();
		}

		self::assertCount(100_000, array_unique($ruts), 'every RUT a run draws is its own');
		self::assertMatchesRegularExpression('/^\d{8}-[\dK]$/', $ruts[0]);
	}
}
