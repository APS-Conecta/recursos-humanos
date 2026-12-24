<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Unit;

use OCA\RecursosHumanos\Ledger\MovementKind;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * What a person reads is written as literals (AGENTS.md, Strings; recursos-humanos#1, Testing
 * Decisions): no translation layer. Its «tú» (AGENTS.md, Language) is the org's voice check,
 * .github/workflows/aps-voice-check.yml.
 */
class StringsTest extends TestCase {
	private const APP_DIR = __DIR__ . '/../..';
	/** A translation call or import, PHP or JS: $l->t(…), t('app', …) in a template, window.n('app', …). */
	private const TRANSLATION = '/\bIL10N\b|->t\(|->n\(|@nextcloud\/l10n|\b[tn]\(\s*[\'"]\w+[\'"]\s*,/';

	/** @return array<string, string> each file a person's text lives in, by its path in the repo */
	private function sources(): array {
		$files = ['appinfo/info.xml' => self::APP_DIR . '/appinfo/info.xml'];
		foreach (['lib' => '/\.php$/', 'src' => '/\.(js|vue)$/', 'templates' => '/\.php$/'] as $dir => $pattern) {
			$found = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::APP_DIR . "/$dir", RecursiveDirectoryIterator::SKIP_DOTS));
			foreach ($found as $file) {
				$path = substr($file->getPathname(), strlen(self::APP_DIR) + 1);
				// src/aps/ is aps-common's copy (make aps-sync): its text is the package's.
				if (preg_match($pattern, $path) === 1 && !str_starts_with($path, 'src/aps/')) {
					$files[$path] = $file->getPathname();
				}
			}
		}
		self::assertArrayHasKey('lib/Controller/ApiController.php', $files);
		self::assertArrayHasKey('src/App.vue', $files);
		return $files;
	}

	public function testTheAppHasNoTranslationLayer(): void {
		self::assertDirectoryDoesNotExist(self::APP_DIR . '/l10n', 'the screens are Spanish literals; there is nothing to translate');
		foreach ($this->sources() as $path => $file) {
			self::assertDoesNotMatchRegularExpression(self::TRANSLATION, (string)file_get_contents($file),
				"$path calls a translation API: write the Spanish text as a literal");
		}
	}

	/** MOVEMENT_KINDS is the screens' copy of MovementKind::label(), which the Cartola and the Record sheet read. */
	public function testTheScreensNameEveryMovementKind(): void {
		$source = (string)file_get_contents(self::APP_DIR . '/src/ledger.js');
		self::assertSame(1, preg_match('/^export const MOVEMENT_KINDS = \{$(.*?)^\}$/ms', $source, $block), 'src/ledger.js has no MOVEMENT_KINDS block');
		preg_match_all('/^\t(\w+): \'([^\']*)\',$/m', $block[1], $entries);
		$labels = [];
		foreach (MovementKind::cases() as $kind) {
			$labels[$kind->value] = $kind->label();
		}
		self::assertEquals($labels, array_combine($entries[1], $entries[2]));
	}

	public function testNoVendorNameReachesWhatAPersonReads(): void {
		foreach ($this->sources() as $path => $file) {
			// The holiday refresh's address is the one place the online list is named (recursos-humanos#1, Style).
			if ($path !== 'lib/WorkingDays/PublicHolidays.php') {
				self::assertStringNotContainsStringIgnoringCase('boostr', (string)file_get_contents($file), "$path names the online holiday list's vendor: say «revisada en línea»");
			}
		}
	}
}
