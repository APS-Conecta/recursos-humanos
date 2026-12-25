<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\RecordSheet;

use APS\Common\Text;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Person;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\RegimeLine;
use OCA\RecursosHumanos\Db\RegimeLineMapper;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Ledger\LeaveType;
use OCA\RecursosHumanos\Ledger\Ledger;
use OCA\RecursosHumanos\Ledger\LegalLeaveType;
use OCA\RecursosHumanos\People\People;
use OCA\RecursosHumanos\People\Regime;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Spanish;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserManager;

/**
 * The Initial load (recursos-humanos#19, #118, CONTEXT.md), the bulk correction of records: HR
 * downloads the Excel template, changes what is wrong and uploads it; every changed row is
 * checked and previewed before «Guardar» saves anything.
 *
 * - **The template** has a «Personas» row for each record with its current values
 *   (balanceSheet()), where an empty Jefatura starts as the one the person's Team group names
 *   (Access::teamJefatura()) and only «Guardar» saves it, and an «Instrucciones» sheet that also
 *   lists the accounts the Jefatura dropdown offers; the Régimen, Turno and Jefatura dropdowns
 *   refuse other values.
 * - **Rows are matched by account.** An account without a record is refused; the load makes none.
 * - **A cell left as the record has it changes nothing**, a Balance's too, so a changed row's
 *   other Balances take the Recount; a row that changes nothing is left out.
 * - **The preview writes nothing.** It shows each changed row's Recount and, when the row changes
 *   it, the Jefatura before and after. It refuses what the sidebar would (People::loadPreview),
 *   and a Balance not between 0 and what its period's year grants the corrected record by today,
 *   in whole or half steps. «Guardar» reads the same file again and saves each accepted row with
 *   People::load, all or none.
 * - **The previous period's Annual leave**, which the person accumulated, has its own column:
 *   the two periods Accumulation keeps at most (CONTEXT.md) are that one and this year's.
 * - **A corrected Record sheet** (recursos-humanos#20, story 69) comes back through the same
 *   path: its «Saldos» sheet has the «Personas» columns.
 *
 * @psalm-import-type RecursosHumanosInitialLoadRow from ResponseDefinitions
 * @psalm-import-type XlsxSheet from XlsxWriter
 * @psalm-import-type LoadChanges from People
 * @psalm-type Checked = RecursosHumanosInitialLoadRow&array{changes: LoadChanges, typed: list<array{LeaveType, int, float, string}>}
 */
class InitialLoad {
	public const SHEET = 'Personas';
	/** The Record sheet's sheet of records and Balances, in the «Personas» columns. */
	public const BALANCE_SHEET = 'Saldos';
	private const INSTRUCTIONS = 'Instrucciones';
	/** What an upload may weigh: a filled template of 2000 people weighs about 150 KB. */
	private const MAX_BYTES = 5 * 1024 * 1024;
	/** The most filled rows an upload may carry. */
	private const MAX_ROWS = 2000;
	/** The «Personas» columns before the Balances. */
	private const ACCOUNT = 'Cuenta';
	private const NAME = 'Nombre en la cuenta';
	private const START = 'Fecha de ingreso';
	private const PRIOR = 'Servicio anterior (meses)';
	private const REGIME = 'Régimen';
	private const SHIFT = 'Turno';
	private const JEFATURA = 'Jefatura (cuenta)';
	private const COLUMNS = [self::ACCOUNT, self::NAME, self::START, self::PRIOR, self::REGIME, self::SHIFT, self::JEFATURA];
	private const YES = 'Sí';
	private const NO = 'No';
	/** A Balance column's header, by its Leave type's title; the previous period's, also by its year. */
	private const BALANCE_COLUMN = 'Saldo %s';
	private const PREVIOUS_COLUMN = 'Saldo %s %d';
	/** Excel's day count of 31 December 9999. */
	private const LAST_DAY = 2958465;

	/** What each upload's refusals say, by the sheet it reads: the Initial load's template, or a corrected Record sheet. */
	private const UPLOADS = [
		self::SHEET => ['only' => 'Solo Recursos Humanos hace la carga inicial.', 'none' => 'Elige la planilla de la carga inicial para subirla.',
			'again' => 'descarga la plantilla y complétala'],
		self::BALANCE_SHEET => ['only' => 'Solo Recursos Humanos sube la planilla de respaldo corregida.', 'none' => 'Elige la planilla de respaldo corregida para subirla.',
			'again' => 'corrige la planilla de respaldo de la carpeta «Recursos Humanos»'],
	];
	private const TOO_HEAVY = 'La planilla pesa más de 5 MB.';
	private const NO_SHEET = 'La planilla no trae la hoja «%s»: %s.';
	private const NO_COLUMN = 'La hoja «%s» no trae la columna «%s»: %s.';
	private const TOO_MANY = 'La hoja «%s» trae más de 2000 filas completadas.';
	private const SAME_ACCOUNT = 'Esta cuenta ya viene en una fila anterior de la planilla.';
	private const NOT_READY = 'Su ficha todavía no está lista: vuelve a intentarlo en una hora.';
	private const NO_ACCOUNT = 'No encontramos esa cuenta.';
	private const SHIFT_KIND = 'Elige Sí o No en la columna «Turno».';
	private const REASON = 'Carga inicial: saldo %d de %s el %s.';

	public function __construct(
		private People $people,
		private PersonMapper $records,
		private RegimeLineMapper $regimes,
		private Ledger $ledger,
		private RuleBook $rules,
		private Access $access,
		private Accounts $accounts,
		private IUserManager $users,
		private ITempManager $temp,
		private ITimeFactory $time,
	) {
	}

	/**
	 * The template's bytes.
	 *
	 * @throws Forbidden not an HR officer
	 */
	public function template(string $actor): string {
		$this->mustWrite($actor, self::SHEET);
		$accounts = [];
		$this->users->callForAllUsers(static function (IUser $user) use (&$accounts): void {
			if ($user->isEnabled()) {
				$accounts[$user->getUID()] = $user->getDisplayName();
			}
		});
		uasort($accounts, static fn (string $a, string $b): int => strcmp(Text::fold($a), Text::fold($b)));

		$year = Day::year(Day::today($this->time));
		$types = $this->balanceTypes($year);
		$sheet = $this->balanceSheet();
		$jefatura = (int)array_search(self::JEFATURA, self::COLUMNS, true);
		foreach ($sheet['rows'] as $i => $row) {
			$user = $row[$jefatura] === '' ? $this->users->get((string)$row[0]) : null;
			if ($user !== null) {
				$sheet['rows'][$i][$jefatura] = $this->access->teamJefatura($user);
			}
		}
		$people = $sheet['rows'];
		$last = self::MAX_ROWS + 1;
		$column = static fn (string $header): string => XlsxWriter::column((int)array_search($header, $people[0], true) + 1);
		$validations = [
			['range' => "{$column(self::START)}2:{$column(self::START)}$last", 'type' => 'date', 'operator' => 'greaterThanOrEqual', 'formula' => '1',
				'error' => 'Escribe la fecha de ingreso como fecha, por ejemplo 04-03-2019.'],
			['range' => "{$column(self::PRIOR)}2:{$column(self::PRIOR)}$last", 'type' => 'whole', 'operator' => 'greaterThanOrEqual', 'formula' => '0',
				'error' => People::PRIOR],
			['range' => "{$column(self::JEFATURA)}2:{$column(self::JEFATURA)}$last", 'type' => 'list', 'formula' => sprintf('%s!$D$2:$D$%d', self::INSTRUCTIONS, count($accounts) + 1),
				'error' => 'Elige la cuenta de la jefatura de la lista de la hoja «Instrucciones».'],
			['range' => "{$column(self::REGIME)}2:{$column(self::REGIME)}$last", 'type' => 'list',
				'formula' => '"' . implode(',', array_map(static fn (Regime $regime): string => $regime->title(), Regime::cases())) . '"',
				'error' => 'Elige el régimen de la lista.'],
			['range' => "{$column(self::SHIFT)}2:{$column(self::SHIFT)}$last", 'type' => 'list', 'formula' => '"' . self::YES . ',' . self::NO . '"',
				'error' => self::SHIFT_KIND],
		];
		if ($types !== []) {
			$validations[] = ['range' => XlsxWriter::column(count(self::COLUMNS) + 1) . '2:' . XlsxWriter::column(count($people[0])) . $last,
				'type' => 'decimal', 'operator' => 'greaterThanOrEqual', 'formula' => '0', 'error' => 'Escribe el saldo de hoy, en días enteros o medios días.'];
		}

		$lines = [
			['Carga inicial de «Recursos Humanos»', null, null, 'Cuentas', 'Nombre'],
			['En la hoja «Personas» hay una fila por cada ficha, con sus datos de hoy. Cambia lo que haya que corregir: las filas que dejes igual no cambian nada, salvo las que traen una jefatura propuesta.'],
			['Fecha de ingreso: el día en que empezó en el establecimiento, por ejemplo 04-03-2019.'],
			['Servicio anterior (meses): los meses de servicio público anterior que se le reconocen; en blanco es 0.'],
			['Régimen: Estatuto APS u Honorarios / sin derecho, desde su fecha de ingreso. Si la ficha tiene más de un régimen, cámbialo desde la ficha, en «Personal».'],
			['Turno: Sí si hace turnos, No si no.'],
			['Jefatura (cuenta): la cuenta de su jefatura directa, de la lista de la derecha; en blanco, sus solicitudes las decide el Director/a. Si la ficha no tiene jefatura, la planilla propone la de su sector o unidad, que queda en la ficha al guardar: cámbiala o bórrala si no corresponde.'],
			['Saldos: lo que le queda hoy de cada permiso de este año, en días enteros o medios días. El saldo que cambies queda como lo escribas; el que dejes igual o en blanco queda como resulte de las correcciones.'],
			[sprintf('Saldo Feriado legal %1$d: lo que le queda hoy del feriado legal de %1$d que acumuló, en días enteros o medios días. Nunca se guardan más de dos períodos: el de %1$d y el de este año.', $year - 1)],
			['Luego sube la planilla en «Ajustes › Carga inicial»: la app muestra cada fila que cambia, con su recálculo, y las rechazadas con su motivo. Nada se guarda hasta que pulses «Guardar».'],
		];
		$instructions = [];
		$choices = array_keys($accounts);
		for ($i = 0; $i < max(count($lines), count($choices) + 1); $i++) {
			$instructions[] = $i === 0 ? $lines[0] : [$lines[$i][0] ?? null, null, null, isset($choices[$i - 1]) ? (string)$choices[$i - 1] : null, $accounts[$choices[$i - 1] ?? ''] ?? null];
		}

		$path = $this->temp->getTemporaryFile('.xlsx');
		XlsxWriter::write($path, [
			self::SHEET => $sheet + ['validations' => $validations],
			self::INSTRUCTIONS => ['rows' => $instructions, 'widths' => [110, 2, 2, 18, 28]],
		]);
		$bytes = (string)file_get_contents($path);
		unlink($path);
		return $bytes;
	}

	/**
	 * Every filled row of the uploaded file's $sheet (SHEET or BALANCE_SHEET), checked, nothing written.
	 *
	 * @return list<RecursosHumanosInitialLoadRow>
	 * @throws Forbidden not an HR officer
	 * @throws Refused no file, or one the load cannot read
	 */
	public function preview(string $actor, ?string $path, string $sheet): array {
		$this->mustWrite($actor, $sheet);
		return array_map(self::view(...), $this->check($actor, $path, $sheet));
	}

	/**
	 * «Guardar»: every filled row of the uploaded file's $sheet (SHEET or BALANCE_SHEET), checked
	 * again, and each accepted one saved: the record's corrections and Balances, all or none.
	 *
	 * @return array{rows: list<RecursosHumanosInitialLoadRow>, saved: int}
	 * @throws Forbidden not an HR officer
	 * @throws Refused no file, or one the load cannot read
	 */
	public function apply(string $actor, ?string $path, string $sheet): array {
		$this->mustWrite($actor, $sheet);
		$rows = $this->check($actor, $path, $sheet);
		$saved = 0;
		foreach ($rows as $i => $row) {
			if ($row['reason'] !== null) {
				continue;
			}
			try {
				$this->people->load($actor, $row['uid'], $row['changes'], $row['typed']);
				$saved++;
			} catch (Refused $e) {
				$rows[$i]['reason'] = $e->getMessage();
			}
		}
		return ['rows' => array_map(self::view(...), $rows), 'saved' => $saved];
	}

	/**
	 * The «Personas» columns with a row for each record as it stands today, the Record sheet's
	 * «Saldos» and the template's «Personas»: its values and its Balances of this year and the previous period's Annual leave.
	 *
	 * @return XlsxSheet
	 */
	public function balanceSheet(): array {
		$today = Day::today($this->time);
		$types = $this->balanceTypes(Day::year($today));
		// Records first: each is saved with its Regime line, so the lines read after hold every one listed.
		$records = $this->records->all();
		$lines = [];
		foreach ($this->regimes->all() as $line) {
			$lines[$line->getUid()][] = $line;
		}
		$rows = [[...self::COLUMNS, ...array_keys($types)]];
		foreach ($records as $person) {
			$uid = $person->getUid();
			$movements = $this->ledger->of($uid);
			$record = self::recordColumns($person, $lines[$uid] ?? [], $today);
			$record[self::START] = XlsxWriter::serial($person->getStartDate());
			$row = [$uid, $person->getName(), ...array_values($record)];
			foreach ($types as [$type, $period]) {
				$row[] = $this->ledger->balance($movements, $period, $type)['balance'];
			}
			$rows[] = $row;
		}
		return ['rows' => $rows, 'widths' => [18, 28, 16, 14, 24, 8, 18, ...array_fill(0, count($types), 16)],
			'dates' => [(int)array_search(self::START, self::COLUMNS, true) + 1]];
	}

	/**
	 * @return list<Checked>
	 * @throws Refused
	 */
	private function check(string $actor, ?string $path, string $sheet): array {
		if ($path === null) {
			throw new Refused(self::UPLOADS[$sheet]['none']);
		}
		if ((int)filesize($path) > self::MAX_BYTES) {
			throw new Refused(self::TOO_HEAVY);
		}
		$workbook = XlsxReader::open($path);
		if (!$workbook->has($sheet)) {
			throw new Refused(sprintf(self::NO_SHEET, $sheet, self::UPLOADS[$sheet]['again']));
		}
		$today = Day::today($this->time);
		$types = $this->balanceTypes(Day::year($today));
		$headers = null;
		$rows = [];
		$filled = 0;
		$accounts = [];
		foreach ($workbook->cells($sheet) as $number => $cells) {
			if ($headers === null) {
				$headers = self::headers($cells, $sheet);
				continue;
			}
			$values = [];
			foreach ($headers as $header => $column) {
				$values[$header] = [trim($cells[$column][0] ?? ''), $cells[$column][1] ?? false];
			}
			if (array_filter(array_diff_key($values, [self::ACCOUNT => 0, self::NAME => 0]), static fn (array $cell): bool => $cell[0] !== '') === []) {
				continue;
			}
			if (++$filled > self::MAX_ROWS) {
				throw new Refused(sprintf(self::TOO_MANY, $sheet));
			}
			$row = $this->row($actor, $number, $values, $types, $today, $accounts);
			if ($row !== null) {
				$rows[] = $row;
			}
		}
		if ($headers === null) {
			throw new Refused(sprintf(self::NO_COLUMN, $sheet, self::ACCOUNT, self::UPLOADS[$sheet]['again']));
		}
		return $rows;
	}

	/**
	 * One filled row, checked against its account's record: with its changes, typed Balances and
	 * Recount when it is accepted, its reason when not, and null when it changes nothing.
	 *
	 * @param array<string, array{string, bool}> $values each column's trimmed value and whether it is a saved number, by header
	 * @param array<string, array{LeaveType, int}> $types each Balance column's Leave type and period, by its header
	 * @param array<string, true> $accounts the accounts of the rows before, grown here
	 * @return Checked|null
	 */
	private function row(string $actor, int $number, array $values, array $types, string $today, array &$accounts): ?array {
		$uid = $values[self::ACCOUNT][0];
		$person = $uid === '' ? null : $this->records->byUid($uid);
		$row = ['row' => $number, 'uid' => $uid, 'name' => ($uid === '' ? null : $this->users->get($uid)?->getDisplayName()) ?? $person?->getName(),
			'reason' => null, 'jefatura' => null, 'balances' => [], 'recount' => [], 'changes' => [], 'typed' => []];
		try {
			if (isset($accounts[$uid])) {
				throw new Refused(self::SAME_ACCOUNT);
			}
			$accounts[$uid] = true;
			if ($person === null) {
				throw new Refused($uid !== '' && $this->users->userExists($uid) ? self::NOT_READY : self::NO_ACCOUNT);
			}
			$row['changes'] = self::changes($values, self::recordColumns($person, $this->regimes->of($person->getUid()), $today));
			$held = $this->ledger->of($person->getUid());
			$typed = [];
			foreach ($types as $header => [$type, $period]) {
				$cell = $values[$header][0] ?? '';
				// Anything that is no number is refused as a Balance below 0 is.
				$balance = preg_match('/^-?\d+([.,]\d+)?$/', $cell) === 1 ? (float)str_replace(',', '.', $cell) : -1.0;
				if ($cell !== '' && $balance !== (float)$this->ledger->balance($held, $period, $type)['balance']) {
					$typed[] = [$type, $period, $balance];
				}
			}
			if ($row['changes'] === [] && $typed === []) {
				return null;
			}
			[$corrected, $lines, $row['recount']] = $this->people->loadPreview($actor, $person->getUid(), $row['changes']);
			if ($corrected->getJefatura() !== $person->getJefatura()) {
				$row['jefatura'] = array_map(fn (?string $jefatura): ?array => $jefatura === null ? null : $this->accounts->view($jefatura),
					['before' => $person->getJefatura(), 'after' => $corrected->getJefatura()]);
			}
			foreach ($typed as [$type, $period, $balance]) {
				$this->people->granted($corrected, $lines, $type, $period, $balance);
				$row['balances'][] = ['leaveType' => $type->id(), 'leaveTypeTitle' => $type->title(), 'period' => $period, 'balance' => $balance];
				$row['typed'][] = [$type, $period, $balance, sprintf(self::REASON, $period,
					Spanish::quantity($balance, $type->measure(), $this->ledger->unit($type, $today)), Spanish::day($today))];
			}
		} catch (Refused $e) {
			$row['reason'] = $e->getMessage();
			$row['jefatura'] = null;
			$row['balances'] = [];
			$row['recount'] = [];
		}
		return $row;
	}

	/**
	 * A record's columns as balanceSheet() writes them: start date, prior service, the Regime in
	 * force today (or on a start date still to come), shift and Jefatura.
	 *
	 * @param list<RegimeLine> $lines the person's, oldest first
	 * @return array<string, string|int>
	 */
	private static function recordColumns(Person $person, array $lines, string $today): array {
		return [self::START => $person->getStartDate(), self::PRIOR => $person->getPriorMonths(),
			self::REGIME => Regime::inForce($lines, max($today, $person->getStartDate()))?->title() ?? '',
			self::SHIFT => $person->getShift() ? self::YES : self::NO, self::JEFATURA => (string)$person->getJefatura()];
	}

	/**
	 * What a row's record columns change in the record, read as the load reads them.
	 *
	 * @param array<string, array{string, bool}> $values
	 * @param array<string, string|int> $record recordColumns()'s
	 * @return LoadChanges
	 * @throws Refused prior service that is no number of months, or a shift that is neither Sí nor No
	 */
	private static function changes(array $values, array $record): array {
		$changes = [];
		$start = self::day($values[self::START]);
		if ($start !== $record[self::START]) {
			$changes['startDate'] = $start;
		}
		$months = self::months($values[self::PRIOR][0]);
		if ($months !== $record[self::PRIOR]) {
			$changes['priorMonths'] = $months;
		}
		$title = $values[self::REGIME][0];
		if ($title !== $record[self::REGIME]) {
			// A title of no Regime stays '', which People refuses.
			$changes['regime'] = '';
			foreach (Regime::cases() as $case) {
				if ($case->title() === $title) {
					$changes['regime'] = $case->value;
				}
			}
		}
		$shift = $values[self::SHIFT][0];
		if ($shift !== $record[self::SHIFT]) {
			$changes['shift'] = match ($shift) {
				self::YES => true,
				self::NO => false,
				default => throw new Refused(self::SHIFT_KIND),
			};
		}
		if ($values[self::JEFATURA][0] !== $record[self::JEFATURA]) {
			$changes['jefatura'] = $values[self::JEFATURA][0];
		}
		return $changes;
	}

	/**
	 * Each Balance column's Leave type and period, by its header: $year's of every Leave type that
	 * keeps a Balance, and the previous period's Annual leave after this year's.
	 *
	 * @return array<string, array{LeaveType, int}>
	 */
	private function balanceTypes(int $year): array {
		$types = [];
		foreach ($this->rules->leaveTypes() as $type) {
			if ($type->keepsBalance()) {
				$types[sprintf(self::BALANCE_COLUMN, $type->title())] = [$type, $year];
			}
			if ($type === LegalLeaveType::AnnualLeave) {
				$types[sprintf(self::PREVIOUS_COLUMN, $type->title(), $year - 1)] = [$type, $year - 1];
			}
		}
		return $types;
	}

	/**
	 * The header row's columns, by header: every one before the Balances, and the Balances it has.
	 *
	 * @param array<int, array{string, bool}> $cells
	 * @return array<string, int>
	 * @throws Refused a column before the Balances is missing
	 */
	private static function headers(array $cells, string $sheet): array {
		$headers = [];
		foreach ($cells as $column => [$header]) {
			$headers[trim($header)] ??= $column;
		}
		foreach (self::COLUMNS as $header) {
			if (!isset($headers[$header])) {
				throw new Refused(sprintf(self::NO_COLUMN, $sheet, $header, self::UPLOADS[$sheet]['again']));
			}
		}
		return $headers;
	}

	/**
	 * A start date cell as YYYY-MM-DD: a date Excel saved (its day count), or text typed as
	 * DD-MM-YYYY, DD/MM/YYYY or YYYY-MM-DD; anything else as typed, for People::loadPreview() to refuse.
	 *
	 * @param array{string, bool} $cell
	 */
	private static function day(array $cell): string {
		[$value, $number] = $cell;
		if ($number && preg_match('/^\d+$/', $value) === 1 && (int)$value >= 1 && (int)$value <= self::LAST_DAY) {
			return gmdate('Y-m-d', ((int)$value - XlsxWriter::UNIX_DAY) * 86400);
		}
		if (preg_match('#^(\d{1,2})[-/](\d{1,2})[-/](\d{4})$#', $value, $parts) === 1) {
			return sprintf('%04d-%02d-%02d', $parts[3], $parts[2], $parts[1]);
		}
		return $value;
	}

	/**
	 * The prior service cell: empty is 0, else a whole number of months that fits its column.
	 *
	 * @throws Refused
	 */
	private static function months(string $value): int {
		if ($value === '') {
			return 0;
		}
		if (preg_match('/^\d{1,9}$/', $value) !== 1) {
			throw new Refused(People::PRIOR);
		}
		return (int)$value;
	}

	/**
	 * @param Checked $row
	 * @return RecursosHumanosInitialLoadRow
	 */
	private static function view(array $row): array {
		unset($row['changes'], $row['typed']);
		return $row;
	}

	/** @throws Forbidden */
	private function mustWrite(string $actor, string $sheet): void {
		if (!$this->access->writes($actor)) {
			throw new Forbidden(self::UPLOADS[$sheet]['only']);
		}
	}
}
