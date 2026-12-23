<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** A seam test calls the shared helpers of SeamTestCase.php and Workbooks.php; it declares no copy of one. */
class SeamHelpersTest extends TestCase {
	private const SEAM_DIR = __DIR__ . '/../seam';
	/** PHPUnit's own hooks: a test file overrides them and calls the parent's, which is no copy. */
	private const HOOKS = ['tearDown', 'tearDownAfterClass'];

	/** @return list<string> the functions a seam file declares, read as text */
	private function declared(string $path): array {
		preg_match_all('/^\s*(?:(?:public|protected|private|static|final)\s+)*function\s+&?(\w+)/m', (string)file_get_contents($path), $found);
		return $found[1];
	}

	public function testNoSeamTestRedeclaresASharedHelper(): void {
		$shared = [];
		foreach (['SeamTestCase.php', 'Workbooks.php'] as $file) {
			$found = $this->declared(self::SEAM_DIR . "/$file");
			self::assertNotEmpty($found, "no function found in tests/seam/$file");
			$shared = array_merge($shared, array_diff($found, self::HOOKS));
		}
		$tests = glob(self::SEAM_DIR . '/*Test.php') ?: [];
		self::assertNotEmpty($tests, 'no tests/seam/*Test.php found');
		$copies = [];
		foreach ($tests as $test) {
			foreach (array_intersect($this->declared($test), $shared) as $method) {
				$copies[] = 'tests/seam/' . basename($test) . " declares $method()";
			}
		}
		self::assertSame([], $copies, 'call the shared helper of SeamTestCase.php or Workbooks.php instead');
	}
}
