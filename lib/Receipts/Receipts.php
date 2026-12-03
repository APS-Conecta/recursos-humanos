<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Receipts;

use DateTimeImmutable;
use DateTimeZone;
use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\RecordSheet\TeamFolder;
use OCA\RecursosHumanos\Requests\Capacity;
use OCA\RecursosHumanos\Requests\RequestKind;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\Vendor\Dompdf\Dompdf;
use OCA\RecursosHumanos\Vendor\Dompdf\Options;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use OCP\ITempManager;
use OCP\Template\ITemplateManager;

/**
 * Receipts (recursos-humanos#1, Receipts; #21): the Receipt of a Registered Request, the PDF the
 * person signs for the paper personnel file. When HR registers the Request, the app renders it from
 * templates/receipt.php with dompdf and the suite's fonts embedded (scripts/vendor-receipt.sh),
 * keeps it in the app's data, where the Request's «Comprobante» downloads it, and files a copy in
 * the restricted folder (TeamFolder) as «Comprobante folio N.pdf». It carries the establishment, the
 * person, their RUT and cargo, the Leave type, the dates, the days counted and skipped, the Balance
 * after, the full trail with each decision's capacity and Delegation, the outside document of the
 * Director's Request, «Ingresada por» and «Ingresada después» when they apply, and the lines for
 * the signatures of the Funcionario/a, the Jefatura directa and the Director/a.
 *
 * @psalm-import-type RecursosHumanosRequest from ResponseDefinitions
 * @psalm-import-type RecursosHumanosAvailable from ResponseDefinitions
 */
class Receipts {
	public const FILE = 'Comprobante folio %d.pdf';
	/**
	 * The app's config key for the establishment's name the Receipt is headed with: the suite's Provisionador sets it
	 * on install and on every upgrade, and the operator sets it with occ on a server installed otherwise.
	 */
	public const ESTABLISHMENT = 'establishment';
	private const FOLDER = 'receipts';
	private const FONTS = __DIR__ . '/../Vendor/Fonts';
	private const NONE = 'Esta solicitud no tiene comprobante.';
	/** How a trail step reads, as the screens write it (src/requests.js). */
	private const STEPS = ['asked' => 'Pidió', 'approved' => 'Aprobó', 'rejected' => 'Rechazó', 'adjusted' => 'Ajustó los días', 'registered' => 'Registró',
		'withdrawn' => 'Desistió', 'cancellationAsked' => 'Pidió la anulación', 'cancellationConfirmed' => 'Confirmó la anulación',
		'cancellationNotConfirmed' => 'No confirmó la anulación', 'cancellationRegistered' => 'Registró la anulación',
		'informed' => 'Informó la ausencia', 'acknowledged' => 'Tomó conocimiento'];
	private const HALVES = ['morning' => 'mañana', 'afternoon' => 'tarde'];

	public function __construct(
		private IAppData $appData,
		private TeamFolder $folder,
		private ITemplateManager $templates,
		private ITempManager $temp,
		private IAppConfig $config,
		private PersonMapper $people,
	) {
	}

	/**
	 * Renders the Receipt of the Registered $request, keeps it, and files it in the restricted
	 * folder as the HR officer $officer reaches it, when they do.
	 *
	 * @param RecursosHumanosRequest $request as HR reads it, just registered
	 * @param list<RecursosHumanosAvailable> $after the Balance of each year it touches, after its Movements
	 */
	public function file(string $officer, array $request, array $after): void {
		$bytes = $this->render($request, $after);
		$name = $request['id'] . '.pdf';
		$folder = $this->receipts();
		if ($folder->fileExists($name)) {
			$folder->getFile($name)->putContent($bytes);
		} else {
			$folder->newFile($name, $bytes);
		}
		$this->folder->write($officer, sprintf(self::FILE, (int)$request['folio']), $bytes);
	}

	/**
	 * The Receipt of the Request $id and its file name.
	 *
	 * @return array{string, string}
	 * @throws DoesNotExistException the Request has no Receipt
	 */
	public function read(int $id, int $folio): array {
		try {
			return [$this->receipts()->getFile($id . '.pdf')->getContent(), sprintf(self::FILE, $folio)];
		} catch (NotFoundException) {
			throw new DoesNotExistException(self::NONE);
		}
	}

	/**
	 * @param RecursosHumanosRequest $request
	 * @param list<RecursosHumanosAvailable> $after
	 */
	private function render(array $request, array $after): string {
		$person = $this->people->byUid($request['person']['uid']);
		$unit = Unit::from($request['unit']);
		$measure = Measure::from($request['measure']);
		$quantity = static fn (float $quantity): string => Spanish::quantity($quantity, $measure, $unit);
		$html = $this->templates->getTemplate(Application::APP_ID, 'receipt')->fetchPage([
			'fonts' => realpath(self::FONTS),
			'establishment' => $this->config->getValueString(Application::APP_ID, self::ESTABLISHMENT),
			'folio' => (int)$request['folio'],
			'name' => $person === null ? $request['person']['name'] : $person->getGivenNames() . ' ' . $person->getSurnames(),
			'rut' => $request['person']['rut'],
			'cargo' => implode(', ', $request['person']['cargos']),
			'leaveType' => $request['kind'] === RequestKind::Accumulation->value
				? sprintf('Acumulación del feriado legal %d', Day::year($request['to'])) : $request['leaveTypeTitle'],
			'dates' => $this->dates($request),
			'days' => $request['adjustedDays'] === null ? $quantity($request['days'])
				: sprintf('%s, ajustados por Recursos Humanos (la app contó %s)', $quantity($request['adjustedDays']), Spanish::number($request['days'])),
			'skipped' => implode(', ', array_map(static fn (array $day): string => sprintf('%s (%s)', Spanish::day($day['date']),
				$day['reason'] === 'weekend' ? 'fin de semana' : (string)($day['name'] ?? 'día feriado')), $request['skipped'])),
			'after' => array_map(static fn (array $line): string => sprintf('%d: %s', $line['year'], $quantity($line['balance'])), $after),
			'outsideDocument' => $request['outsideDocument'] === null ? ''
				: sprintf('N° %s del %s', $request['outsideDocument']['number'], Spanish::day($request['outsideDocument']['date'])),
			'trail' => array_map(fn (array $step): array => $this->step($request, $step), $request['trail']),
		]);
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

	/** @param RecursosHumanosRequest $request «del 2 al 6 de marzo de 2026», «el 2 de marzo de 2026, medio día en la mañana» or an Accumulation's «al cierre de 2026». */
	private function dates(array $request): string {
		if ($request['kind'] === RequestKind::Accumulation->value) {
			return sprintf('Al cierre de %d', Day::year($request['to']));
		}
		$range = ucfirst(Spanish::range($request['from'], $request['to']));
		return $request['half'] === null ? $range : sprintf('%s, medio día en la %s', $range, self::HALVES[$request['half']]);
	}

	/**
	 * A trail step as the Receipt prints it: what was done and by whom, in what capacity, when, on
	 * which Delegation, and the asked step's marks.
	 *
	 * @param RecursosHumanosRequest $request
	 * @param array<string, mixed> $step
	 * @return array{what: string, when: string, delegation: string, marks: list<string>, note: string}
	 */
	private function step(array $request, array $step): array {
		$capacity = $step['capacity'] === null ? '' : ' ' . Capacity::from($step['capacity'])->phrase($step['standsInFor']['name'] ?? null);
		$marks = [];
		if ($step['kind'] === 'asked') {
			$marks = array_values(array_filter([
				$request['enteredBy'] === null ? null : sprintf('Ingresada por %s en nombre de %s', $request['enteredBy']['name'], $request['person']['name']),
				$request['late'] ? 'Ingresada después' : null,
			]));
		}
		$at = (new DateTimeImmutable('@' . $step['at']))->setTimezone(new DateTimeZone(Day::ZONE));
		return [
			'what' => sprintf('%s%s · %s', self::STEPS[$step['kind']] ?? $step['kind'], $capacity, $step['actor']['name']),
			'when' => sprintf('%s, %s', Spanish::day($at->format('Y-m-d')), $at->format('H:i')),
			'delegation' => $step['delegation'] === null ? ''
				: sprintf('Resolución exenta N° %s del %s', $step['delegation']['number'], Spanish::day($step['delegation']['date'])),
			'marks' => $marks,
			'note' => (string)$step['note'],
		];
	}

	private function receipts(): ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $this->appData->newFolder(self::FOLDER);
		}
	}
}
