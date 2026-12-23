<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * «Carga inicial» (recursos-humanos#19): HR downloads the Excel template of the accounts without
 * a record, fills it, and uploads it; the app checks every row and previews the accepted and the
 * refused ones with their reason, and only «Guardar» completes the accepted records and sets
 * each typed Balance with one «Carga inicial» Movement.
 *
 * The workbooks are read and filled as a spreadsheet program would (Workbooks).
 */
class InitialLoadTest extends SeamTestCase {
	use Workbooks;

	private const PREVIEW = self::APP . '/initial-load/preview';
	private const HR = 'role-recursos-humanos';
	private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
	private const TRAINING = 'Saldo Capacitación';

	private static string $officer;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
	}

	public function testTheTemplateListsTheAccountsWithoutARecordWithDropdownsThatRefuseOtherValues(): void {
		$waiting = self::person();
		$recorded = self::person();
		self::completes(self::$officer, $recorded);

		$answer = self::download(self::$officer, self::TEMPLATE);
		$path = self::saved($answer['body']);

		self::assertSame([200, self::XLSX], [$answer['status'], $answer['type']]);
		self::assertSame([self::SHEET, 'Instrucciones'], self::sheets($path));
		self::assertSame([self::ACCOUNT, 'Nombre en la cuenta', 'Nombres', 'Apellidos', 'Fecha de ingreso', 'Servicio anterior (meses)',
			'Jefatura (cuenta)', 'Régimen', self::ANNUAL_LEAVE, sprintf(self::ACCUMULATED, self::thisYear() - 1), self::ADMINISTRATIVE_DAYS, self::TRAINING],
			array_slice(self::headers($path), 0, 12));
		$rows = self::byColumn($path, self::SHEET, self::ACCOUNT);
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
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, [
			// Sixteen years of service: 20 días hábiles of Annual leave this year (Ley 19.378 art. 18).
			[$veteran, ['Nombres' => 'Valentina Paz', 'Apellidos' => 'Soto Ibarra', 'Fecha de ingreso' => self::serial(($year - 16) . '-03-04'),
				'Jefatura (cuenta)' => $jefatura, 'Régimen' => 'Estatuto APS', self::ANNUAL_LEAVE => 8, self::ADMINISTRATIVE_DAYS => 6, self::TRAINING => 4.5]],
			[$honorarios, ['Nombres' => 'Tomás', 'Apellidos' => 'Muñoz Rojas', 'Fecha de ingreso' => sprintf('10-06-%d', $year - 3),
				'Servicio anterior (meses)' => 26, 'Régimen' => 'Honorarios / sin derecho']],
			[$iso, ['Nombres' => 'Ana', 'Apellidos' => 'Pérez Vidal', 'Fecha de ingreso' => sprintf('%d-01-15', $year - 2),
				'Régimen' => 'Estatuto APS', self::TRAINING => '2,5']],
			[$slashed, ['Nombres' => 'Luis', 'Apellidos' => 'Araya Díaz', 'Fecha de ingreso' => sprintf('04/03/%d', $year - 5),
				'Régimen' => 'Estatuto APS']],
		]);

		$preview = self::upload(self::$officer, self::PREVIEW, $path);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		$rows = array_column($preview['data']['rows'], null, 'uid');
		$filled = [$veteran, $honorarios, $iso, $slashed];
		self::assertEqualsCanonicalizing($filled, array_keys($rows), 'a row with nothing typed is left out');
		self::assertSame([null, null, null, null], array_column(array_values($rows), 'reason'));
		self::assertArrayNotHasKey('rut', $rows[$veteran]);
		self::assertSame([['annualLeave', $year, 8.0], ['administrativeDay', $year, 6.0], ['training', $year, 4.5]],
			array_map(static fn (array $balance): array => [$balance['leaveType'], $balance['period'], (float)$balance['balance']], $rows[$veteran]['balances']));
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::APP . "/people/$veteran")['status'], 'nothing is written before «Guardar»');
		self::assertFalse(self::entry(self::$officer, $veteran)['complete']);

		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame(201, $saved['status'], json_encode($saved['data']));
		self::assertSame(4, $saved['data']['saved']);
		$person = self::ocs(self::$officer, 'GET', self::APP . "/people/$veteran")['data']['person'];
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

		$byUid = static fn (string $uid): array => self::ocs(self::$officer, 'GET', self::APP . '/people/' . $uid)['data']['person'];
		self::assertSame([sprintf('%d-06-10', $year - 3), 26, 'honorarios'],
			[$byUid($honorarios)['startDate'], $byUid($honorarios)['priorMonths'], $byUid($honorarios)['regime']]);
		self::assertSame(sprintf('%d-01-15', $year - 2), $byUid($iso)['startDate']);
		self::assertSame(2.5, (float)array_column($byUid($iso)['days']['balances'], 'balance', 'leaveType')['training']);
		self::assertSame(sprintf('%d-03-04', $year - 5), $byUid($slashed)['startDate']);
	}

	public function testAnnualLeaveAccumulatedLastYearLoadsIntoThatPeriodBesideThisYears(): void {
		$year = self::thisYear();
		$person = self::person();
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		// Four years of service: 15 días hábiles of Annual leave last year and this year (Ley 19.378 art. 18).
		self::fill($path, [[$person, ['Nombres' => 'Carla', 'Apellidos' => 'Fuentes Lagos', 'Fecha de ingreso' => self::serial(($year - 4) . '-03-04'),
			'Régimen' => 'Estatuto APS', self::ANNUAL_LEAVE => 15, sprintf(self::ACCUMULATED, $year - 1) => 6.5]]]);

		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame([201, 1, null], [$saved['status'], $saved['data']['saved'], $saved['data']['rows'][0]['reason']], json_encode($saved['data']));
		self::assertSame([['annualLeave', $year, 15.0], ['annualLeave', $year - 1, 6.5]],
			array_map(static fn (array $balance): array => [$balance['leaveType'], $balance['period'], (float)$balance['balance']], $saved['data']['rows'][0]['balances']));
		$loaded = self::ocs(self::$officer, 'GET', self::APP . "/people/$person")['data']['person'];
		self::assertSame([[$year - 1, 6.5], [$year, 15]], self::periods(self::$officer, 'annualLeave', $person), 'the accumulated Annual leave keeps its own period, oldest first');
		$accumulated = array_values(array_filter($loaded['movements'], static fn (array $movement): bool => $movement['kind'] === 'initialLoad'));
		self::assertSame([['annualLeave', $year - 1, self::today(), 6.5]],
			array_map(static fn (array $movement): array => [$movement['leaveType'], $movement['period'], $movement['date'], (float)$movement['quantity']], $accumulated),
			'one «Carga inicial» Movement, dated today, sets the previous period; this year\'s typed Balance is what the year grants');
	}

	public function testEachRefusedRowCarriesItsReasonAndIsNotSaved(): void {
		$year = self::thisYear();
		$start = self::serial(($year - 4) . '-03-04');
		$good = static fn (array $change = []): array => array_filter(array_replace(['Nombres' => 'Valentina Paz',
			'Apellidos' => 'Soto Ibarra', 'Fecha de ingreso' => $start, 'Régimen' => 'Estatuto APS'], $change), static fn ($value): bool => $value !== null);
		$recorded = self::person();
		self::completes(self::$officer, $recorded);
		$twice = self::person();
		$self = self::person();
		$cases = [
			[$twice, $good(), null],
			[$twice, $good(), 'Esta cuenta ya viene en una fila anterior de la planilla.'],
			[self::person(), $good(['Nombres' => null]), 'Escribe los nombres y los apellidos.'],
			[self::person(), $good(['Apellidos' => str_repeat('a', 201)]), 'Los nombres y los apellidos van en a lo más 200 caracteres cada uno.'],
			[self::person(), $good(['Fecha de ingreso' => null]), 'Elige la fecha de ingreso.'],
			[self::person(), $good(['Fecha de ingreso' => '31-02-2020']), 'Elige la fecha de ingreso.'],
			[self::person(), $good(['Servicio anterior (meses)' => 'tres']), 'El servicio público anterior va en meses: un número entero desde 0.'],
			[self::person(), $good(['Servicio anterior (meses)' => 1234567890]), 'El servicio público anterior va en meses: un número entero desde 0.'],
			[self::person(), $good(['Jefatura (cuenta)' => self::nobody()]), 'Esa jefatura no es una cuenta del establecimiento.'],
			[$self, $good(['Jefatura (cuenta)' => $self]), 'Una persona no puede ser su propia jefatura.'],
			[self::person(), $good(['Régimen' => 'Contrata']), 'Elige el régimen: Estatuto APS u Honorarios / sin derecho.'],
			[self::nobody(), $good(), 'No encontramos esa cuenta.'],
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
		self::assertSame(1, $saved['data']['saved']);
		foreach ($cases as [$uid, , $reason]) {
			if ($reason !== null && !in_array($uid, [$twice, $recorded], true) && !str_starts_with($uid, 'nobody-')) {
				self::assertNull(self::entry(self::$officer, $uid)['days'], "$uid's row was refused, so its record stays unwritten");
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
			'text' => self::saved('Cuenta;Nombres'),
			'heavy' => self::saved(random_bytes(5 * 1024 * 1024 + 1)),
			'bomb' => self::bomb(),
			'sheet' => self::edited(self::download(self::$officer, self::TEMPLATE)['body'], 'xl/workbook.xml', 'name="Personas"', 'name="Hoja1"'),
			'header' => self::edited(self::download(self::$officer, self::TEMPLATE)['body'], 'xl/worksheets/sheet1.xml', '>Nombres</t>', '>Nombre legal</t>'),
			'rows' => self::tooManyRows(self::download(self::$officer, self::TEMPLATE)['body'], self::SHEET),
		};
		$reason = match ($fault) {
			'none' => 'Elige la planilla de la carga inicial para subirla.',
			'text' => 'El archivo no es una planilla Excel (.xlsx).',
			'heavy' => 'La planilla pesa más de 5 MB.',
			'bomb' => 'La planilla es demasiado grande para leerla (más de 20 MB descomprimida).',
			'sheet' => 'La planilla no trae la hoja «Personas»: descarga la plantilla y complétala.',
			'header' => 'La hoja «Personas» no trae la columna «Nombres»: descarga la plantilla y complétala.',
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

	/** @return list<string> the «Personas» headers, in column order */
	private static function headers(string $path): array {
		return array_values(self::cells($path, self::SHEET)[1]);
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
}
