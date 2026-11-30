<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\RecordSheet;

use APS\Common\Text;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Movement;
use OCA\RecursosHumanos\Db\Person;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\RegimeLine;
use OCA\RecursosHumanos\Db\RegimeLineMapper;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Ledger\Grants;
use OCA\RecursosHumanos\Ledger\LeaveType;
use OCA\RecursosHumanos\Ledger\Ledger;
use OCA\RecursosHumanos\Ledger\LegalLeaveType;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\Ledger\MovementKind;
use OCA\RecursosHumanos\People\People;
use OCA\RecursosHumanos\People\Regime;
use OCA\RecursosHumanos\People\Rut;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Spanish;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserManager;

/**
 * The Initial load (recursos-humanos#19, CONTEXT.md): HR downloads the Excel template, fills it
 * and uploads it; every row is checked and previewed before «Guardar» saves anything.
 *
 * - **The template** has a «Personas» row for each enabled account without a record, prefilled
 *   with its account and name, and an «Instrucciones» sheet that also lists the accounts the
 *   Jefatura dropdown offers; the Régimen and Jefatura dropdowns refuse other values.
 * - **A row is checked as «Completar ficha» checks a record** (People::draft), and also refused
 *   when its account or RUT came in an earlier row, or when a Balance is not between 0 and what
 *   its period's year grants the person by today, in whole or half steps. A row with nothing
 *   typed but its account and name is left out.
 * - **The previous period's Annual leave**, which the person accumulated, has its own column:
 *   the two periods Accumulation keeps at most (CONTEXT.md) are that one and this year's.
 * - **The preview writes nothing.** «Guardar» reads the same file again and saves each accepted
 *   row with People::save: the record, its first Regime line (from the start date), the year's
 *   grants due by today, and one «Carga inicial» Movement dated today in its period for each
 *   typed Balance that differs from what the grants give, so the Balance is the one typed
 *   (ADR 0001).
 * - **A corrected Record sheet** (recursos-humanos#20, story 69) comes back through the same
 *   checked path: its «Saldos» sheet has the «Personas» columns (balanceSheet()). A row of an
 *   account without a record is checked as above; a row of a record must keep the record's
 *   columns as the sheet wrote them, and each typed Balance that differs from the record's is
 *   previewed, then saved by «Guardar» as one correction (People::correctBalance). A row that
 *   changes no Balance is left out.
 *
 * @psalm-import-type RecursosHumanosInitialLoadRow from ResponseDefinitions
 * @psalm-import-type XlsxSheet from XlsxWriter
 * @psalm-type Correction = array{LeaveType, int, float, string}
 * @psalm-type Checked = RecursosHumanosInitialLoadRow&array{record: array{Person, RegimeLine, list<Movement>}|null, corrections: list<Correction>}
 */
class InitialLoad {
	use TTransactional;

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
	private const RUT = 'RUT';
	private const GIVEN_NAMES = 'Nombres';
	private const SURNAMES = 'Apellidos';
	private const START = 'Fecha de ingreso';
	private const PRIOR = 'Servicio anterior (meses)';
	private const JEFATURA = 'Jefatura (cuenta)';
	private const REGIME = 'Régimen';
	private const COLUMNS = [self::ACCOUNT, self::NAME, self::RUT, self::GIVEN_NAMES, self::SURNAMES, self::START, self::PRIOR, self::JEFATURA, self::REGIME];
	/** A Balance column's header, by its Leave type's title; the previous period's, also by its year. */
	private const BALANCE_COLUMN = 'Saldo %s';
	private const PREVIOUS_COLUMN = 'Saldo %s %d';
	/** Excel's day count of 31 December 9999. */
	private const LAST_DAY = 2958465;
	/** The trail note of a record the Initial load completed. */
	private const NOTE = 'Carga inicial';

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
	private const RECORD_CHANGED = 'Los datos de la ficha se corrigen en «Personal»: en la planilla de respaldo corrige solo los saldos.';
	private const SAME_ACCOUNT = 'Esta cuenta ya viene en una fila anterior de la planilla.';
	private const SAME_RUT = 'Este RUT ya viene en una fila anterior de la planilla.';
	private const BALANCE = 'El saldo de %s %d va de 0 a %s, en %s: lo que ese año le concede hasta hoy.';
	private const REASON = 'Carga inicial: saldo %d de %s el %s.';
	private const CORRECTION_REASON = 'Planilla de respaldo corregida: saldo %d de %s el %s.';

	public function __construct(
		private People $people,
		private PersonMapper $records,
		private RegimeLineMapper $regimes,
		private Grants $grants,
		private Ledger $ledger,
		private RuleBook $rules,
		private Access $access,
		private IUserManager $users,
		private ITempManager $temp,
		private ITimeFactory $time,
		private IDBConnection $db,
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
		$recorded = array_fill_keys(array_map(static fn (Person $person): string => $person->getUid(), $this->records->all()), true);

		$year = Day::year(Day::today($this->time));
		$types = $this->balanceTypes($year);
		$people = [[...self::COLUMNS, ...array_keys($types)]];
		foreach ($accounts as $uid => $name) {
			if (!isset($recorded[(string)$uid])) {
				$people[] = [(string)$uid, $name];
			}
		}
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
		];
		if ($types !== []) {
			$validations[] = ['range' => XlsxWriter::column(count(self::COLUMNS) + 1) . '2:' . XlsxWriter::column(count($people[0])) . $last,
				'type' => 'decimal', 'operator' => 'greaterThanOrEqual', 'formula' => '0', 'error' => 'Escribe el saldo de hoy, en días enteros o medios días.'];
		}

		$lines = [
			['Carga inicial de «Recursos Humanos»', null, null, 'Cuentas', 'Nombre'],
			['En la hoja «Personas» hay una fila por cada cuenta que aún no tiene ficha. Completa las de las personas que vas a cargar: las filas que dejes en blanco no se cargan.'],
			['RUT: con su dígito verificador, con o sin puntos, por ejemplo 12.345.678-5.'],
			['Nombres y Apellidos: los legales, como en su cédula.'],
			['Fecha de ingreso: el día en que empezó en el establecimiento, por ejemplo 04-03-2019.'],
			['Servicio anterior (meses): los meses de servicio público anterior que se le reconocen; en blanco es 0.'],
			['Jefatura (cuenta): la cuenta de su jefatura directa, de la lista de la derecha; en blanco, sus solicitudes las decide el Director/a.'],
			['Régimen: Estatuto APS u Honorarios / sin derecho, desde su fecha de ingreso.'],
			['Saldos: lo que le queda hoy de cada permiso de este año, en días enteros o medios días; en blanco queda lo que el año le concede hasta hoy.'],
			[sprintf('Saldo Feriado legal %1$d: lo que le queda hoy del feriado legal de %1$d que acumuló, en días enteros o medios días; en blanco no le queda. Nunca se guardan más de dos períodos: el de %1$d y el de este año.', $year - 1)],
			['Luego sube la planilla en «Ajustes › Carga inicial»: la app revisa cada fila y te muestra las aceptadas y las rechazadas con su motivo. Nada se guarda hasta que pulses «Guardar».'],
		];
		$instructions = [];
		$choices = array_keys($accounts);
		for ($i = 0; $i < max(count($lines), count($choices) + 1); $i++) {
			$instructions[] = $i === 0 ? $lines[0] : [$lines[$i][0] ?? null, null, null, isset($choices[$i - 1]) ? (string)$choices[$i - 1] : null, $accounts[$choices[$i - 1] ?? ''] ?? null];
		}

		$path = $this->temp->getTemporaryFile('.xlsx');
		XlsxWriter::write($path, [
			self::SHEET => ['rows' => $people, 'widths' => [18, 28, 14, 22, 22, 16, 14, 18, 24, ...array_fill(0, count($types), 16)],
				'dates' => [(int)array_search(self::START, self::COLUMNS, true) + 1], 'validations' => $validations],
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
	 * again, and each accepted one saved: a new record, or a record's corrections, all or none.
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
			if ($row['record'] === null && $row['corrections'] === []) {
				continue;
			}
			try {
				if ($row['record'] !== null) {
					[$person, $line, $movements] = $row['record'];
					$this->people->save($actor, $person, $line, self::NOTE, $movements);
				} else {
					$this->atomic(function () use ($actor, $row): void {
						foreach ($row['corrections'] as [$type, $period, $days, $reason]) {
							$this->people->correctBalance($actor, (string)$row['rut'], $type->id(), $period, $days, $reason);
						}
					}, $this->db);
				}
				$saved++;
			} catch (Refused $e) {
				$rows[$i]['reason'] = $e->getMessage();
			}
		}
		return ['rows' => array_map(self::view(...), $rows), 'saved' => $saved];
	}

	/**
	 * The Record sheet's «Saldos»: the «Personas» columns, with a row for each record as it
	 * stands today and its Balances of this year and the previous period's Annual leave.
	 *
	 * @return XlsxSheet
	 */
	public function balanceSheet(): array {
		$today = Day::today($this->time);
		$types = $this->balanceTypes(Day::year($today));
		$lines = [];
		foreach ($this->regimes->all() as $line) {
			$lines[$line->getUid()][] = $line;
		}
		$rows = [[...self::COLUMNS, ...array_keys($types)]];
		foreach ($this->records->all() as $person) {
			$uid = $person->getUid();
			$movements = $this->ledger->of($uid);
			$record = self::recordColumns($person, $lines[$uid] ?? [], $today);
			$record[self::START] = XlsxWriter::serial($person->getStartDate());
			$row = [$uid, $this->users->get($uid)?->getDisplayName() ?? $uid, ...array_values($record)];
			foreach ($types as [$type, $period]) {
				$row[] = $this->ledger->balance($movements, $period, $type)['balance'];
			}
			$rows[] = $row;
		}
		return ['rows' => $rows, 'widths' => [18, 28, 14, 22, 22, 16, 14, 18, 24, ...array_fill(0, count($types), 16)],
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
		$ruts = [];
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
			$row = $this->row($actor, $number, $values, $types, $today, $accounts, $ruts, $sheet === self::BALANCE_SHEET);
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
	 * One filled row, checked: with its record, Regime line and «Carga inicial» Movements when it is accepted, its reason when not.
	 * With $corrects, a row of a record is checked against it instead: with its corrections when it is accepted, its reason
	 * when not, and null when it changes no Balance.
	 *
	 * @param array<string, array{string, bool}> $values each column's trimmed value and whether it is a saved number, by header
	 * @param array<string, array{LeaveType, int}> $types each Balance column's Leave type and period, by its header
	 * @param array<string, true> $accounts the accounts of the rows before, grown here
	 * @param array<string, true> $ruts the RUTs of the rows before, grown here
	 * @return Checked|null
	 */
	private function row(string $actor, int $number, array $values, array $types, string $today, array &$accounts, array &$ruts, bool $corrects): ?array {
		$uid = $values[self::ACCOUNT][0];
		$rut = $values[self::RUT][0];
		$row = ['row' => $number, 'uid' => $uid, 'name' => $uid === '' ? null : $this->users->get($uid)?->getDisplayName(), 'rut' => null,
			'reason' => null, 'balances' => [], 'record' => null, 'corrections' => []];
		try {
			$row['rut'] = Rut::canonical($rut);
		} catch (Refused) {
			// draft() refuses it below, with its reason.
		}
		$recorded = $corrects && $uid !== '' ? $this->records->byUid($uid) : null;
		try {
			if ($recorded === null) {
				$regime = '';
				foreach (Regime::cases() as $case) {
					$regime = $case->title() === $values[self::REGIME][0] ? $case->value : $regime;
				}
				$start = self::day($values[self::START]);
				[$person, $line] = $this->people->draft($uid, $rut, $values[self::GIVEN_NAMES][0], $values[self::SURNAMES][0], $start, $regime, $start,
					self::months($values[self::PRIOR][0]), false, $values[self::JEFATURA][0] ?: null);
				$lines = [$line];
				$held = [];
			} else {
				$person = $recorded;
				$lines = $this->regimes->of($uid);
				if (self::typedRecord($values) !== self::recordColumns($person, $lines, $today)) {
					throw new Refused(self::RECORD_CHANGED);
				}
				$row['rut'] = $person->getRut();
				$held = $this->ledger->of($uid);
			}
			if (isset($accounts[$uid])) {
				throw new Refused(self::SAME_ACCOUNT);
			}
			if (isset($ruts[$person->getRut()])) {
				throw new Refused(self::SAME_RUT);
			}

			$year = Day::year($today);
			$granted = [];
			$movements = [];
			foreach ($types as $header => [$type, $period]) {
				$typed = $values[$header][0] ?? '';
				if ($typed === '') {
					continue;
				}
				$balance = preg_match('/^\d+([.,]\d+)?$/', $typed) === 1 ? (float)str_replace(',', '.', $typed) : -1.0;
				// A record's Balance the row leaves as the sheet wrote it is not checked again.
				$difference = $recorded === null ? 0.0 : $balance - $this->ledger->balance($held, $period, $type)['balance'];
				if ($recorded !== null && $difference === 0.0) {
					continue;
				}
				// The previous period's grants were all due by its 31 December.
				$granted[$period] ??= $this->grants->owedBy($person, $lines, $period, $period === $year ? $today : "$period-12-31");
				$most = $granted[$period][$type->id()] ?? 0.0;
				if ($balance < 0 || $balance > $most || !Measure::inHalfSteps($balance)) {
					throw new Refused(sprintf(self::BALANCE, $type->title(), $period, Spanish::number($most),
						$type->measure() === Measure::Hours ? 'horas enteras o medias horas' : 'días enteros o medios días'));
				}
				$row['balances'][] = ['leaveType' => $type->id(), 'leaveTypeTitle' => $type->title(), 'period' => $period, 'balance' => $balance];
				if ($recorded !== null) {
					$row['corrections'][] = [$type, $period, $difference, sprintf(self::CORRECTION_REASON, $period,
						Spanish::quantity($balance, $type->measure(), $this->ledger->unit($type, $today)), Spanish::day($today))];
					continue;
				}
				// People::save writes this year's grants due by today, and none of the previous period.
				$written = $period === $year ? $most : 0.0;
				if ($balance !== $written) {
					$movement = $this->ledger->movement($uid, $type, MovementKind::InitialLoad, $today, $balance - $written, null, sprintf(self::REASON,
						$period, Spanish::quantity($balance, $type->measure(), $this->ledger->unit($type, $today)), Spanish::day($today)));
					$movement->setPeriodYear($period);
					$movement->setActor($actor);
					$movements[] = $movement;
				}
			}
			if ($recorded === null) {
				$row['record'] = [$person, $lines[0], $movements];
			}
		} catch (Refused $e) {
			$row['reason'] = $e->getMessage();
			$row['balances'] = [];
			$row['corrections'] = [];
		}
		$accounts[$uid] = true;
		if ($row['rut'] !== null) {
			$ruts[$row['rut']] = true;
		}
		return $recorded !== null && $row['reason'] === null && $row['corrections'] === [] ? null : $row;
	}

	/**
	 * A record's columns as balanceSheet() writes them and a corrected row must keep them: RUT,
	 * names, start date, prior service, Jefatura and the Regime in force today.
	 *
	 * @param list<RegimeLine> $lines the person's, oldest first
	 * @return array<string, string|int>
	 */
	private static function recordColumns(Person $person, array $lines, string $today): array {
		return [self::RUT => $person->getRut(), self::GIVEN_NAMES => $person->getGivenNames(), self::SURNAMES => $person->getSurnames(),
			self::START => $person->getStartDate(), self::PRIOR => $person->getPriorMonths(), self::JEFATURA => (string)$person->getJefatura(),
			self::REGIME => Regime::inForce($lines, $today)?->title() ?? ''];
	}

	/**
	 * A row's record columns as recordColumns() gives them, read as the load reads them.
	 *
	 * @param array<string, array{string, bool}> $values
	 * @return array<string, string|int>
	 */
	private static function typedRecord(array $values): array {
		try {
			$rut = Rut::canonical($values[self::RUT][0]);
		} catch (Refused) {
			$rut = $values[self::RUT][0];
		}
		return [self::RUT => $rut, self::GIVEN_NAMES => $values[self::GIVEN_NAMES][0], self::SURNAMES => $values[self::SURNAMES][0],
			self::START => self::day($values[self::START]), self::PRIOR => preg_match('/^\d{1,9}$/', $values[self::PRIOR][0]) === 1 ? (int)$values[self::PRIOR][0] : -1,
			self::JEFATURA => $values[self::JEFATURA][0], self::REGIME => $values[self::REGIME][0]];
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
	 * DD-MM-YYYY, DD/MM/YYYY or YYYY-MM-DD; anything else as typed, for draft() to refuse.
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
		unset($row['record'], $row['corrections']);
		return $row;
	}

	/** @throws Forbidden */
	private function mustWrite(string $actor, string $sheet): void {
		if (!$this->access->writes($actor)) {
			throw new Forbidden(self::UPLOADS[$sheet]['only']);
		}
	}
}
