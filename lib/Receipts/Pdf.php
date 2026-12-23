<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Receipts;

use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Vendor\Dompdf\Dompdf;
use OCA\RecursosHumanos\Vendor\Dompdf\Options;
use OCP\ITempManager;
use OCP\Template\ITemplateManager;

/**
 * A template of this app as a letter-size PDF, with dompdf and the suite's fonts embedded
 * (scripts/vendor-receipt.sh): how the Receipt and the Cartola de días are rendered.
 */
class Pdf {
	private const FONTS = __DIR__ . '/../Vendor/Fonts';

	public function __construct(
		private ITemplateManager $templates,
		private ITempManager $temp,
	) {
	}

	/** @param array<string, mixed> $fields the template's, besides `fonts` */
	public function render(string $template, array $fields): string {
		$html = $this->templates->getTemplate(Application::APP_ID, $template)->fetchPage(['fonts' => realpath(self::FONTS)] + $fields);
		$dompdf = new Dompdf($this->options());
		$dompdf->loadHtml($html, 'UTF-8');
		$dompdf->setPaper('letter');
		$dompdf->render();
		return (string)$dompdf->output();
	}

	/**
	 * Dompdf reads no remote address and runs no script; it reads the HTML's stylesheet and the
	 * suite's fonts, and writes the fonts' metrics in a temporary folder.
	 */
	private function options(): Options {
		$work = (string)$this->temp->getTemporaryFolder();
		$options = new Options(['fontDir' => $work, 'fontCache' => $work, 'tempDir' => $work, 'isRemoteEnabled' => false,
			'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
		$options->setChroot([$options->getRootDir(), (string)realpath(self::FONTS)]);
		return $options;
	}
}
