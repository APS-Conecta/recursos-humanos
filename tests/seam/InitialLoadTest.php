<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use ZipArchive;

/**
 * «Carga inicial» (recursos-humanos#19): HR downloads the Excel template of the accounts without
 * a record, fills it, and uploads it; the app checks every row and previews the accepted and the
 * refused ones with their reason, and only «Guardar» completes the accepted records and sets
 * each typed Balance with one «Carga inicial» Movement.
 *
 * The workbooks are read and filled here with ZipArchive and DOM, as a spreadsheet program
 * would: a filled text cell is a shared string, the form Excel and LibreOffice save.
 */
class InitialLoadTest extends SeamTestCase {
	private const TEMPLATE = self::APP . '/initial-load/template';
	private const PREVIEW = self::APP . '/initial-load/preview';
	private const LOAD = self::APP . '/initial-load';
	private const HR = 'role-recursos-humanos';
	private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
	private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	private const SHEET = 'Personas';
	private const ACCOUNT = 'Cuenta';
	private const ANNUAL_LEAVE = 'Saldo Feriado legal';
	private const ADMINISTRATIVE_DAYS = 'Saldo Días administrativos';
	private const TRAINING = 'Saldo Capacitación';
	/** The column of the previous period's Annual leave, by its year. */
	private const ACCUMULATED = 'Saldo Feriado legal %d';
	private const BALANCE = 'El saldo de %s %d va de 0 a %s, en días enteros o medios días: lo que ese año le concede hasta hoy.';

	private static string $officer;
	/** @var list<string> the workbooks this class wrote */
	private static array $files = [];

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
	}

	public static function tearDownAfterClass(): void {
		array_map('unlink', self::$files);
		self::$files = [];
		parent::tearDownAfterClass();
	}

	public function testTheTemplateListsTheAccountsWithoutARecordWithDropdownsThatRefuseOtherValues(): void {
		$waiting = self::person();
		$recorded = self::person();
		self::completes(self::$officer, $recorded);

		$answer = self::download(self::$officer, self::TEMPLATE);
		$path = self::saved($answer['body']);

		self::assertSame([200, self::XLSX], [$answer['status'], $answer['type']]);
		self::assertSame([self::SHEET, 'Instrucciones'], self::sheets($path));
		self::assertSame([self::ACCOUNT, 'Nombre en la cuenta', 'RUT', 'Nombres', 'Apellidos', 'Fecha de ingreso', 'Servicio anterior (meses)',
			'Jefatura (cuenta)', 'Régimen', self::ANNUAL_LEAVE, sprintf(self::ACCUMULATED, self::thisYear() - 1), self::ADMINISTRATIVE_DAYS, self::TRAINING],
			array_slice(self::headers($path), 0, 13));
		$rows = self::rows($path);
		self::assertSame([self::ACCOUNT => $waiting, 'Nombre en la cuenta' => $waiting], $rows[$waiting], 'prefilled with what the app knows');
		self::assertArrayNotHasKey($recorded, $rows, 'an account with a record is not loaded again');

		$validations = self::validations($path);
		self::assertSame(['list', '"Estatuto APS,Honorarios / sin derecho"', true], $validations['Régimen']);
		[$type, $range, $stops] = $validations['Jefatura (cuenta)'];
		self::assertSame(['list', true], [$type, $stops]);
		self::assertMatchesRegularExpression('/^Instrucciones!\$D\$2:\$D\$(\d+)$/', $range);
		preg_match('/(\d+)$/', $range, $last);
		$choices = array_column(array_slice(self::cells($path, 'Instrucciones'), 1, (int)$last[1] - 1, true), 'D');
		self::assertContains($waiting, $choices, 'any account may be a Jefatura');
		self::assertContains($recorded, $choices);
	}

	public function testARoundTripCompletesEachFilledRowAndSetsItsBalancesByCargaInicialMovementsOnlyOnGuardar(): void {
		$year = self::thisYear();
		$jefatura = self::person();
		[$veteran, $honorarios, $iso, $slashed] = [self::person(), self::person(), self::person(), self::person()];
		[$veteranRut, $isoRut] = [self::rut(), self::rut()];
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, [
			// Sixteen years of service: 20 días hábiles of Annual leave this year (Ley 19.378 art. 18).
			[$veteran, ['RUT' => $veteranRut, 'Nombres' => 'Valentina Paz', 'Apellidos' => 'Soto Ibarra', 'Fecha de ingreso' => self::serial(($year - 16) . '-03-04'),
				'Jefatura (cuenta)' => $jefatura, 'Régimen' => 'Estatuto APS', self::ANNUAL_LEAVE => 8, self::ADMINISTRATIVE_DAYS => 6, self::TRAINING => 4.5]],
			[$honorarios, ['RUT' => self::rut(), 'Nombres' => 'Tomás', 'Apellidos' => 'Muñoz Rojas', 'Fecha de ingreso' => sprintf('10-06-%d', $year - 3),
				'Servicio anterior (meses)' => 26, 'Régimen' => 'Honorarios / sin derecho']],
			[$iso, ['RUT' => $isoRut, 'Nombres' => 'Ana', 'Apellidos' => 'Pérez Vidal', 'Fecha de ingreso' => sprintf('%d-01-15', $year - 2),
				'Régimen' => 'Estatuto APS', self::TRAINING => '2,5']],
			[$slashed, ['RUT' => self::rut(), 'Nombres' => 'Luis', 'Apellidos' => 'Araya Díaz', 'Fecha de ingreso' => sprintf('04/03/%d', $year - 5),
				'Régimen' => 'Estatuto APS']],
		]);

		$preview = self::upload(self::$officer, self::PREVIEW, $path);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		$rows = array_column($preview['data']['rows'], null, 'uid');
		$filled = [$veteran, $honorarios, $iso, $slashed];
		self::assertEqualsCanonicalizing($filled, array_keys($rows), 'a row with nothing typed is left out');
		self::assertSame([null, null, null, null], array_column(array_values($rows), 'reason'));
		self::assertSame($veteranRut, $rows[$veteran]['rut']);
		self::assertSame([['annualLeave', $year, 8.0], ['administrativeDay', $year, 6.0], ['training', $year, 4.5]],
			array_map(static fn (array $balance): array => [$balance['leaveType'], $balance['period'], (float)$balance['balance']], $rows[$veteran]['balances']));
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::APP . "/people/$veteranRut")['status'], 'nothing is written before «Guardar»');
		self::assertFalse(self::entry(self::$officer, $veteran)['complete']);

		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame(201, $saved['status'], json_encode($saved['data']));
		self::assertSame(4, $saved['data']['saved']);
		$person = self::ocs(self::$officer, 'GET', self::APP . "/people/$veteranRut")['data']['person'];
		self::assertSame([true, ($year - 16) . '-03-04', 0, $jefatura, 'estatutoAps'],
			[$person['complete'], $person['startDate'], $person['priorMonths'], $person['jefatura']['uid'], $person['regime']]);
		self::assertSame('Carga inicial', $person['trail'][0]['reason']);
		$balances = array_column($person['days']['balances'], 'balance', 'leaveType');
		self::assertSame([8.0, 6.0, 4.5], [(float)$balances['annualLeave'], (float)$balances['administrativeDay'], (float)$balances['training']]);
		$loaded = array_values(array_filter($person['movements'], static fn (array $movement): bool => $movement['kind'] === 'initialLoad'));
		self::assertEqualsCanonicalizing([['annualLeave', -12.0], ['training', -0.5]],
			array_map(static fn (array $movement): array => [$movement['leaveType'], (float)$movement['quantity']], $loaded),
			'a typed Balance equal to what the year granted writes no Movement');
		self::assertSame([self::today(), self::$officer, null], [$loaded[0]['date'], $loaded[0]['actor']['uid'], $loaded[0]['ruleVersion']]);
		self::assertStringStartsWith('Carga inicial', $loaded[0]['reason']);

		$byUid = static fn (string $uid): array => self::ocs(self::$officer, 'GET', self::APP . '/people/' . self::entry(self::$officer, $uid)['rut'])['data']['person'];
		self::assertSame([sprintf('%d-06-10', $year - 3), 26, 'honorarios'],
			[$byUid($honorarios)['startDate'], $byUid($honorarios)['priorMonths'], $byUid($honorarios)['regime']]);
		self::assertSame(sprintf('%d-01-15', $year - 2), $byUid($iso)['startDate']);
		self::assertSame(2.5, (float)array_column($byUid($iso)['days']['balances'], 'balance', 'leaveType')['training']);
		self::assertSame(sprintf('%d-03-04', $year - 5), $byUid($slashed)['startDate']);
	}

	public function testAnnualLeaveAccumulatedLastYearLoadsIntoThatPeriodBesideThisYears(): void {
		$year = self::thisYear();
		$person = self::person();
		$rut = self::rut();
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		// Four years of service: 15 días hábiles of Annual leave last year and this year (Ley 19.378 art. 18).
		self::fill($path, [[$person, ['RUT' => $rut, 'Nombres' => 'Carla', 'Apellidos' => 'Fuentes Lagos', 'Fecha de ingreso' => self::serial(($year - 4) . '-03-04'),
			'Régimen' => 'Estatuto APS', self::ANNUAL_LEAVE => 15, sprintf(self::ACCUMULATED, $year - 1) => 6.5]]]);

		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame([201, 1, null], [$saved['status'], $saved['data']['saved'], $saved['data']['rows'][0]['reason']], json_encode($saved['data']));
		self::assertSame([['annualLeave', $year, 15.0], ['annualLeave', $year - 1, 6.5]],
			array_map(static fn (array $balance): array => [$balance['leaveType'], $balance['period'], (float)$balance['balance']], $saved['data']['rows'][0]['balances']));
		$loaded = self::ocs(self::$officer, 'GET', self::APP . "/people/$rut")['data']['person'];
		$periods = array_values(array_filter($loaded['days']['periods'], static fn (array $balance): bool => $balance['leaveType'] === 'annualLeave'));
		self::assertSame([[$year - 1, 6.5], [$year, 15.0]], array_map(static fn (array $balance): array => [$balance['period'], (float)$balance['balance']], $periods),
			'the accumulated Annual leave keeps its own period, oldest first');
		$accumulated = array_values(array_filter($loaded['movements'], static fn (array $movement): bool => $movement['kind'] === 'initialLoad'));
		self::assertSame([['annualLeave', $year - 1, self::today(), 6.5]],
			array_map(static fn (array $movement): array => [$movement['leaveType'], $movement['period'], $movement['date'], (float)$movement['quantity']], $accumulated),
			'one «Carga inicial» Movement, dated today, sets the previous period; this year\'s typed Balance is what the year grants');
	}

	public function testEachRefusedRowCarriesItsReasonAndIsNotSaved(): void {
		$year = self::thisYear();
		$start = self::serial(($year - 4) . '-03-04');
		$good = static fn (array $change = []): array => array_filter(array_replace(['RUT' => self::rut(), 'Nombres' => 'Valentina Paz',
			'Apellidos' => 'Soto Ibarra', 'Fecha de ingreso' => $start, 'Régimen' => 'Estatuto APS'], $change), static fn ($value): bool => $value !== null);
		$recorded = self::person();
		$takenRut = self::completes(self::$officer, $recorded);
		$twiceRut = self::rut();
		// The template lists its rows by name: the first of these two comes first, and keeps the RUT.
		$rutHolders = [self::person(), self::person()];
		sort($rutHolders);
		$twice = self::person();
		$self = self::person();
		$cases = [
			[$rutHolders[0], $good(['RUT' => $twiceRut]), null],
			[$rutHolders[1], $good(['RUT' => $twiceRut]), 'Este RUT ya viene en una fila anterior de la planilla.'],
			[$twice, $good(), null],
			[$twice, $good(), 'Esta cuenta ya viene en una fila anterior de la planilla.'],
			[self::person(), $good(['RUT' => '12.345.678-9']), 'El dígito verificador no corresponde a ese RUT. Revísalo en el documento.'],
			[self::person(), $good(['RUT' => 'abc']), 'Escribe el RUT con su dígito verificador, por ejemplo 12.345.678-5.'],
			[self::person(), $good(['RUT' => $takenRut]), 'Ese RUT ya es de otra persona del establecimiento.'],
			[self::person(), $good(['Nombres' => null]), 'Escribe los nombres y los apellidos.'],
			[self::person(), $good(['Apellidos' => str_repeat('a', 201)]), 'Los nombres y los apellidos van en a lo más 200 caracteres cada uno.'],
			[self::person(), $good(['Fecha de ingreso' => null]), 'Elige la fecha de ingreso.'],
			[self::person(), $good(['Fecha de ingreso' => '31-02-2020']), 'Elige la fecha de ingreso.'],
			[self::person(), $good(['Servicio anterior (meses)' => 'tres']), 'El servicio público anterior va en meses: un número entero desde 0.'],
			[self::person(), $good(['Servicio anterior (meses)' => 1234567890]), 'El servicio público anterior va en meses: un número entero desde 0.'],
			[self::person(), $good(['Jefatura (cuenta)' => 'nobody-' . bin2hex(random_bytes(4))]), 'Esa jefatura no es una cuenta del establecimiento.'],
			[$self, $good(['Jefatura (cuenta)' => $self]), 'Una persona no puede ser su propia jefatura.'],
			[self::person(), $good(['Régimen' => 'Contrata']), 'Elige el régimen: Estatuto APS u Honorarios / sin derecho.'],
			['nobody-' . bin2hex(random_bytes(4)), $good(), 'No encontramos esa cuenta.'],
			[$recorded, $good(), 'Esta persona ya tiene su ficha completa.'],
			// Four years of service: 15 días hábiles of Annual leave this year, and last year.
			[self::person(), $good([self::ANNUAL_LEAVE => 15.5]), sprintf(self::BALANCE, 'Feriado legal', $year, '15')],
			[self::person(), $good([self::ANNUAL_LEAVE => 7.3]), sprintf(self::BALANCE, 'Feriado legal', $year, '15')],
			[self::person(), $good([self::ANNUAL_LEAVE => -1]), sprintf(self::BALANCE, 'Feriado legal', $year, '15')],
			[self::person(), $good([self::ANNUAL_LEAVE => 'ocho']), sprintf(self::BALANCE, 'Feriado legal', $year, '15')],
			[self::person(), $good(['Régimen' => 'Honorarios / sin derecho', self::ADMINISTRATIVE_DAYS => 1]), sprintf(self::BALANCE, 'Días administrativos', $year, '0')],
			[self::person(), $good([sprintf(self::ACCUMULATED, $year - 1) => 15.5]), sprintf(self::BALANCE, 'Feriado legal', $year - 1, '15')],
			// Joined last July: their first year of service ends this year, so last year granted no Annual leave.
			[self::person(), $good(['Fecha de ingreso' => self::serial(($year - 1) . '-07-01'), sprintf(self::ACCUMULATED, $year - 1) => 1]),
				sprintf(self::BALANCE, 'Feriado legal', $year - 1, '0')],
		];
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, array_map(static fn (array $case): array => [$case[0], $case[1]], $cases));
		$expected = array_map(static fn (array $case): array => [$case[0], $case[2]], $cases);

		$preview = self::upload(self::$officer, self::PREVIEW, $path);
		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame([200, 201], [$preview['status'], $saved['status']], json_encode($saved['data']));
		foreach ([$preview['data']['rows'], $saved['data']['rows']] as $rows) {
			self::assertEqualsCanonicalizing($expected, array_map(static fn (array $row): array => [$row['uid'], $row['reason']], $rows));
		}
		self::assertSame(2, $saved['data']['saved']);
		foreach ($cases as [$uid, , $reason]) {
			if ($reason !== null && !in_array($uid, [$twice, $recorded], true) && !str_starts_with($uid, 'nobody-')) {
				self::assertNull(self::entry(self::$officer, $uid)['rut'], "$uid's row was refused, so its record stays unwritten");
			}
		}
	}

	/** @return array<string, array{string, string}> each workbook the load cannot read, through each route that reads one */
	public static function unreadable(): array {
		$faults = ['no file' => 'none', 'not a workbook' => 'text', 'over 5 MB' => 'heavy', 'inflates past 20 MB' => 'bomb',
			'no «Personas» sheet' => 'sheet', 'a header missing' => 'header', 'over 2000 filled rows' => 'rows'];
		$cases = [];
		foreach (['preview' => self::PREVIEW, 'save' => self::LOAD] as $route => $path) {
			foreach ($faults as $name => $fault) {
				$cases["$route: $name"] = [$path, $fault];
			}
		}
		return $cases;
	}

	/**
	 * @dataProvider unreadable
	 */
	public function testAWorkbookTheLoadCannotReadIsRefusedWhole(string $route, string $fault): void {
		$file = match ($fault) {
			'none' => null,
			'text' => self::saved('RUT;Nombres'),
			'heavy' => self::saved(random_bytes(5 * 1024 * 1024 + 1)),
			'bomb' => self::bomb(),
			'sheet' => self::edited('xl/workbook.xml', 'name="Personas"', 'name="Hoja1"'),
			'header' => self::edited('xl/worksheets/sheet1.xml', '>RUT</t>', '>Rut chileno</t>'),
			'rows' => self::tooManyRows(),
		};
		$reason = match ($fault) {
			'none' => 'Elige la planilla de la carga inicial para subirla.',
			'text' => 'El archivo no es una planilla Excel (.xlsx).',
			'heavy' => 'La planilla pesa más de 5 MB.',
			'bomb' => 'La planilla es demasiado grande para leerla (más de 20 MB descomprimida).',
			'sheet' => 'La planilla no trae la hoja «Personas»: descarga la plantilla y complétala.',
			'header' => 'La hoja «Personas» no trae la columna «RUT»: descarga la plantilla y complétala.',
			'rows' => 'La hoja «Personas» trae más de 2000 filas completadas.',
		};

		self::assertSame([422, ['message' => $reason]], self::answer(self::upload(self::$officer, $route, $file)));
	}

	/** @return array<string, array{string}> */
	public static function routes(): array {
		return ['template' => ['template'], 'preview' => ['preview'], 'save' => ['save']];
	}

	/**
	 * @dataProvider routes
	 */
	public function testOnlyHrDownloadsTheTemplateAndPreviewsOrSavesALoad(string $route): void {
		$staff = self::person();
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);

		$answer = match ($route) {
			'template' => self::download($staff, self::TEMPLATE),
			'preview' => self::upload($staff, self::PREVIEW, $path),
			'save' => self::upload($staff, self::LOAD, $path),
		};

		self::assertSame(403, $answer['status']);
		$message = $route === 'template' ? json_decode($answer['body'], true)['ocs']['data']['message'] : $answer['data']['message'];
		self::assertSame('Solo Recursos Humanos hace la carga inicial.', $message);
	}

	/** $bytes in a file of this class's, removed when it ends. */
	private static function saved(string $bytes): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'rh-load-');
		file_put_contents($path, $bytes);
		self::$files[] = $path;
		return $path;
	}

	/** The downloaded template with one part's text changed. */
	private static function edited(string $part, string $from, string $to): string {
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		$zip = self::zip($path);
		$xml = (string)$zip->getFromName($part);
		self::assertStringContainsString($from, $xml);
		$zip->addFromString($part, str_replace($from, $to, $xml));
		$zip->close();
		return $path;
	}

	/** The template with one more filled row than the load reads. */
	private static function tooManyRows(): string {
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, array_map(static fn (int $i): array => ["nobody-$i", ['RUT' => 'x']], range(1, 2001)));
		return $path;
	}

	/** A small file that inflates past what the load reads: a zip bomb's shape. */
	private static function bomb(): string {
		$path = self::saved('');
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
		$zip->addFromString('xl/workbook.xml', '<workbook/>');
		$zip->addFromString('xl/padding.bin', str_repeat("\0", 20 * 1024 * 1024 + 1));
		$zip->close();
		return $path;
	}

	/** A day as Excel saves a date cell: the days since 30 December 1899. */
	private static function serial(string $day): int {
		return intdiv((new DateTimeImmutable($day, new DateTimeZone('UTC')))->getTimestamp(), 86400) + 25569;
	}

	/** @return list<string> the workbook's sheets, in its order */
	private static function sheets(string $path): array {
		$zip = self::zip($path);
		$workbook = self::xml((string)$zip->getFromName('xl/workbook.xml'));
		$zip->close();
		return array_map(static fn (DOMElement $sheet): string => $sheet->getAttribute('name'), iterator_to_array($workbook->getElementsByTagNameNS(self::MAIN, 'sheet')));
	}

	/** @return list<string> the «Personas» headers, in column order */
	private static function headers(string $path): array {
		return array_values(self::cells($path, self::SHEET)[1]);
	}

	/** @return array<string, array<string, string>> each «Personas» row below the headers, by its Cuenta, as header → value */
	private static function rows(string $path): array {
		$cells = self::cells($path, self::SHEET);
		$headers = $cells[1];
		$rows = [];
		foreach (array_slice($cells, 1, null, true) as $row) {
			$named = [];
			foreach ($row as $column => $value) {
				$named[$headers[$column]] = $value;
			}
			$rows[$named[self::ACCOUNT]] = $named;
		}
		return $rows;
	}

	/** @return array<string, array{string, string, bool}> each «Personas» validation by its column's header: type, formula and whether it refuses other values */
	private static function validations(string $path): array {
		$headers = self::cells($path, self::SHEET)[1];
		$zip = self::zip($path);
		$sheet = self::xml((string)$zip->getFromName(self::part($zip, self::SHEET)));
		$zip->close();
		$validations = [];
		foreach ($sheet->getElementsByTagNameNS(self::MAIN, 'dataValidation') as $validation) {
			preg_match('/^([A-Z]+)/', $validation->getAttribute('sqref'), $column);
			$validations[$headers[$column[1]]] = [$validation->getAttribute('type'),
				$validation->getElementsByTagNameNS(self::MAIN, 'formula1')->item(0)?->textContent ?? '',
				$validation->getAttribute('showErrorMessage') === '1' && in_array($validation->getAttribute('errorStyle'), ['', 'stop'], true)];
		}
		return $validations;
	}

	/** @return array<int, array<string, string>> the sheet's cells: row number → column letters → value */
	private static function cells(string $path, string $sheet): array {
		$zip = self::zip($path);
		$strings = self::strings($zip);
		$xml = self::xml((string)$zip->getFromName(self::part($zip, $sheet)));
		$zip->close();
		$cells = [];
		foreach ($xml->getElementsByTagNameNS(self::MAIN, 'c') as $cell) {
			preg_match('/^([A-Z]+)(\d+)$/', $cell->getAttribute('r'), $reference);
			$cells[(int)$reference[2]][$reference[1]] = $cell->getAttribute('t') === 's' ? $strings[(int)$cell->textContent] : $cell->textContent;
		}
		ksort($cells);
		return $cells;
	}

	/**
	 * Types each row's values into «Personas» under their headers, as a person does in a
	 * spreadsheet program: on the account's template row, or on a new row below for an account
	 * the template does not list or one already typed here.
	 *
	 * @param list<array{string, array<string, string|int|float>}> $rows each account and its values by header
	 */
	private static function fill(string $path, array $rows): void {
		$columns = array_flip(self::cells($path, self::SHEET)[1]);
		$zip = self::zip($path);
		$part = self::part($zip, self::SHEET);
		$sheet = self::xml((string)$zip->getFromName($part));
		$strings = self::strings($zip);
		$hadStrings = $zip->locateName('xl/sharedStrings.xml') !== false;

		$data = $sheet->getElementsByTagNameNS(self::MAIN, 'sheetData')->item(0);
		$byAccount = [];
		$last = 0;
		foreach ($data->getElementsByTagNameNS(self::MAIN, 'row') as $row) {
			$last = max($last, (int)$row->getAttribute('r'));
			$first = $row->getElementsByTagNameNS(self::MAIN, 'c')->item(0);
			if ($first !== null && $first->getAttribute('r') === $columns[self::ACCOUNT] . $row->getAttribute('r')) {
				$byAccount[$first->getAttribute('t') === 's' ? $strings[(int)$first->textContent] : $first->textContent] = $row;
			}
		}

		$typed = [];
		foreach ($rows as [$account, $values]) {
			$row = isset($typed[$account]) ? null : ($byAccount[$account] ?? null);
			if ($row === null) {
				$row = $sheet->createElementNS(self::MAIN, 'row');
				$row->setAttribute('r', (string)++$last);
				$data->appendChild($row);
				$values = [self::ACCOUNT => $account] + $values;
			}
			$typed[$account] = true;
			foreach ($values as $header => $value) {
				$reference = $columns[$header] . $row->getAttribute('r');
				$cell = $sheet->createElementNS(self::MAIN, 'c');
				$cell->setAttribute('r', $reference);
				if (is_string($value)) {
					$cell->setAttribute('t', 's');
					$strings[] = $value;
					$value = count($strings) - 1;
				}
				$cell->appendChild($sheet->createElementNS(self::MAIN, 'v', (string)$value));
				foreach ($row->getElementsByTagNameNS(self::MAIN, 'c') as $old) {
					if ($old->getAttribute('r') === $reference) {
						$row->removeChild($old);
						break;
					}
				}
				$row->appendChild($cell);
			}
			$sorted = iterator_to_array($row->getElementsByTagNameNS(self::MAIN, 'c'));
			usort($sorted, static fn (DOMElement $a, DOMElement $b): int => strlen($a->getAttribute('r')) <=> strlen($b->getAttribute('r')) ?: strcmp($a->getAttribute('r'), $b->getAttribute('r')));
			foreach ($sorted as $cell) {
				$row->appendChild($cell);
			}
		}

		$zip->addFromString($part, (string)$sheet->saveXML());
		$shared = new DOMDocument();
		$root = $shared->appendChild($shared->createElementNS(self::MAIN, 'sst'));
		foreach ($strings as $string) {
			$root->appendChild($shared->createElementNS(self::MAIN, 'si'))->appendChild($shared->createElementNS(self::MAIN, 't'))->appendChild($shared->createTextNode($string));
		}
		$zip->addFromString('xl/sharedStrings.xml', (string)$shared->saveXML());
		if (!$hadStrings) {
			$types = (string)$zip->getFromName('[Content_Types].xml');
			$zip->addFromString('[Content_Types].xml', str_replace('</Types>', '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>', $types));
			$relations = (string)$zip->getFromName('xl/_rels/workbook.xml.rels');
			$zip->addFromString('xl/_rels/workbook.xml.rels', str_replace('</Relationships>', '<Relationship Id="rIdStrings" Type="' . self::RELATIONSHIPS . '/sharedStrings" Target="sharedStrings.xml"/></Relationships>', $relations));
		}
		$zip->close();
	}

	/** @return list<string> the workbook's shared strings */
	private static function strings(ZipArchive $zip): array {
		$shared = $zip->getFromName('xl/sharedStrings.xml');
		if ($shared === false) {
			return [];
		}
		return array_map(static fn (DOMElement $string): string => $string->textContent, iterator_to_array(self::xml($shared)->getElementsByTagNameNS(self::MAIN, 'si')));
	}

	/** The zip part that holds the sheet, through the workbook and its relationships. */
	private static function part(ZipArchive $zip, string $sheet): string {
		$targets = [];
		foreach (self::xml((string)$zip->getFromName('xl/_rels/workbook.xml.rels'))->getElementsByTagName('Relationship') as $relation) {
			$targets[$relation->getAttribute('Id')] = 'xl/' . ltrim($relation->getAttribute('Target'), '/');
		}
		foreach (self::xml((string)$zip->getFromName('xl/workbook.xml'))->getElementsByTagNameNS(self::MAIN, 'sheet') as $entry) {
			if ($entry->getAttribute('name') === $sheet) {
				return $targets[$entry->getAttributeNS(self::RELATIONSHIPS, 'id')];
			}
		}
		self::fail("the workbook has no sheet «{$sheet}»");
	}

	private static function zip(string $path): ZipArchive {
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path), 'the download is a zip, as every .xlsx is');
		return $zip;
	}

	private static function xml(string $text): DOMDocument {
		$document = new DOMDocument();
		self::assertTrue($document->loadXML($text));
		return $document;
	}
}
