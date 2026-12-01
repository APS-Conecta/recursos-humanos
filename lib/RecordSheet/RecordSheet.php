<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\RecordSheet;

use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\RequestMapper;
use OCA\RecursosHumanos\Ledger\Absence;
use OCA\RecursosHumanos\Ledger\Ledger;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ITempManager;

/**
 * The Record sheet (ADR 0003, recursos-humanos#20): the Excel copy of every record and Balance,
 * Request and Movement, and this year's and this month's totals, which the background job
 * RecordSheetRewrite writes into the restricted folder (TeamFolder) after each change, as the
 * first HR officer by account reaches the folder. Its sheets:
 *
 * - **Saldos**, in the Initial load's «Personas» columns (InitialLoad::balanceSheet()), so a
 *   corrected copy comes back through the same checked upload;
 * - **Solicitudes**, every Request; a Sick leave reads «Ausente» with its dates alone, since the
 *   Overview groups read the folder too;
 * - **Movimientos**, every Movement of every record;
 * - **Totales**, «Personal › Totales» of the year and of the month (Requests::tally()).
 */
class RecordSheet {
	public const FILE = 'Planilla de respaldo.xlsx';
	private const ABSENT = 'Ausente';
	/** How the screens name each state of a Request and each kind of Movement (src/requests.js, src/ledger.js). */
	private const STATES = ['pending' => 'Pendiente', 'approved' => 'Aprobada', 'rejected' => 'Rechazada', 'registered' => 'Registrada',
		'withdrawn' => 'Desistida', 'cancelled' => 'Anulada', 'informed' => 'Informada', 'acknowledged' => 'En conocimiento'];
	private const KINDS = ['grant' => 'Concesión anual', 'serviceRise' => 'Concesión por años de servicio', 'use' => 'Uso', 'cancellation' => 'Anulación',
		'holidayReturn' => 'Devolución por feriado', 'initialLoad' => 'Carga inicial', 'yearClose' => 'Cierre de año', 'correction' => 'Corrección'];

	public function __construct(
		private TeamFolder $folder,
		private Access $access,
		private InitialLoad $load,
		private PersonMapper $people,
		private RequestMapper $requests,
		private Requests $tally,
		private Ledger $ledger,
		private RuleBook $rules,
		private Accounts $accounts,
		private ITempManager $temp,
		private ITimeFactory $time,
	) {
	}

	/**
	 * Keeps the folder's groups to HR's cargo group and the Overview groups, then writes the sheet
	 * into it; nothing when there is no folder or no HR officer.
	 */
	public function rewrite(): void {
		$writer = $this->access->hrOfficers()[0] ?? null;
		if ($writer === null || !$this->folder->keepGroups($this->access->picked())) {
			return;
		}
		$path = $this->temp->getTemporaryFile('.xlsx');
		XlsxWriter::write($path, [
			InitialLoad::BALANCE_SHEET => $this->load->balanceSheet(),
			'Solicitudes' => $this->requestSheet(),
			'Movimientos' => $this->movementSheet(),
			'Totales' => $this->totalSheet(),
		]);
		$this->folder->write($writer, self::FILE, (string)file_get_contents($path));
		unlink($path);
	}

	/** @return array{rows: list<list<string|int|float|null>>, widths: list<int>, dates: list<int>} */
	private function requestSheet(): array {
		$rows = [['Solicitud', 'Cuenta', 'Nombre', 'RUT', 'Permiso', 'Desde', 'Hasta', 'Días u horas', 'Estado']];
		$ruts = $this->ruts();
		foreach ($this->requests->all() as $request) {
			$uid = $request->getUid();
			$absent = $request->getLeaveType() === Absence::SickLeave->value;
			$rows[] = [$request->getId(), $uid, $this->accounts->name($uid), $ruts[$uid] ?? null,
				$absent ? self::ABSENT : $this->rules->leaveType($request->getLeaveType())?->title() ?? $request->getLeaveType(),
				// An Accumulation has no day.
				$request->getStartsOn() === null ? null : XlsxWriter::serial($request->getStartsOn()),
				$request->getEndsOn() === null ? null : XlsxWriter::serial($request->getEndsOn()),
				$absent ? null : $request->getAdjustedDays() ?? $request->getDays(), self::STATES[$request->getState()] ?? $request->getState()];
		}
		return ['rows' => $rows, 'widths' => [12, 18, 28, 14, 24, 12, 12, 12, 16], 'dates' => [6, 7]];
	}

	/** @return array{rows: list<list<string|int|float|null>>, widths: list<int>, dates: list<int>} */
	private function movementSheet(): array {
		$rows = [['Cuenta', 'Nombre', 'RUT', 'Permiso', 'Período', 'Fecha', 'Movimiento', 'Cantidad', 'Motivo', 'Solicitud']];
		foreach ($this->people->all() as $person) {
			$uid = $person->getUid();
			foreach (array_reverse($this->ledger->of($uid)) as $movement) {
				$view = $this->ledger->view($movement);
				$rows[] = [$uid, $this->accounts->name($uid), $person->getRut(), $view['leaveTypeTitle'], $view['period'], XlsxWriter::serial($view['date']),
					self::KINDS[$view['kind']] ?? $view['kind'], $view['quantity'], $view['reason'], $view['request']];
			}
		}
		return ['rows' => $rows, 'widths' => [18, 28, 14, 24, 10, 12, 28, 10, 60, 12], 'dates' => [6]];
	}

	/** @return array{rows: list<list<string|int|float|null>>, widths: list<int>, dates: list<int>} */
	private function totalSheet(): array {
		$rows = [['Período', 'Desde', 'Hasta', 'Permiso', 'Pedidos', 'Aprobados', 'Registrados', 'Pendientes']];
		foreach (['year' => 'Año', 'month' => 'Mes'] as $period => $title) {
			$totals = $this->tally->tally($period, null);
			foreach ($totals['totals'] as $total) {
				$rows[] = [$title, XlsxWriter::serial($totals['from']), XlsxWriter::serial($totals['to']), $total['leaveTypeTitle'],
					$total['asked'], $total['approved'], $total['registered'], $total['pending']];
			}
		}
		return ['rows' => $rows, 'widths' => [10, 12, 12, 24, 10, 10, 12, 12], 'dates' => [2, 3]];
	}

	/** @return array<string, string> each record's RUT, by account */
	private function ruts(): array {
		$ruts = [];
		foreach ($this->people->all() as $person) {
			$ruts[$person->getUid()] = $person->getRut();
		}
		return $ruts;
	}
}
