<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * «Carga inicial» (recursos-humanos#19, #118), the bulk correction of records: HR downloads the
 * Excel template with every record and its current values (a record without a Jefatura comes with
 * the one its Team group proposes, when it proposes one), changes what is wrong and uploads it;
 * the app previews each changed row with its Recount, and only «Guardar» saves the corrections and
 * sets each typed Balance with a «Carga inicial» Movement.
 *
 * The workbooks are read and filled as a spreadsheet program would (Workbooks).
 */
class InitialLoadTest extends SeamTestCase {
	use Workbooks;

	private const PREVIEW = self::APP . '/initial-load/preview';
	private const HR = 'role-recursos-humanos';
	private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
	private const TRAINING = 'Saldo Capacitación';
	private const NOT_READY = 'Su ficha todavía no está lista: vuelve a intentarlo en una hora.';
	private const SEVERAL_REGIMES = 'Esta ficha tiene más de un régimen: cámbialo desde su ficha, en «Personal».';
	private const SHIFT_KIND = 'Elige Sí o No en la columna «Turno».';

	private static string $officer;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
	}

	public function testTheTemplateListsEveryRecordWithItsCurrentValuesAndDropdownsThatRefuseOtherValues(): void {
		$jefatura = self::person();
		$set = self::person();
		self::completes(self::$officer, $set, ['shift' => true, 'jefatura' => $jefatura]);
		[$waiting] = self::withoutRecord(1);

		$answer = self::download(self::$officer, self::TEMPLATE);
		$path = self::saved($answer['body']);

		self::assertSame([200, self::XLSX], [$answer['status'], $answer['type']]);
		self::assertSame([self::SHEET, 'Instrucciones'], self::sheets($path));
		self::assertSame([self::ACCOUNT, 'Nombre en la cuenta', 'Fecha de ingreso', 'Servicio anterior (meses)',
			'Régimen', 'Turno', 'Jefatura (cuenta)', self::ANNUAL_LEAVE, sprintf(self::ACCUMULATED, self::thisYear() - 1), self::ADMINISTRATIVE_DAYS, self::TRAINING],
			array_slice(self::headers($path), 0, 11));
		$rows = self::byColumn($path, self::SHEET, self::ACCOUNT);
		$person = self::ocs(self::$officer, 'GET', self::APP . "/people/$set")['data']['person'];
		$balances = array_column($person['days']['balances'], 'balance', 'leaveType');
		self::assertSame([$set, $set, (string)self::serial('2019-03-04'), '26', 'Estatuto APS', 'Sí', $jefatura, (string)$balances['annualLeave'], '0', (string)$balances['administrativeDay']],
			array_map(static fn (string $header): ?string => $rows[$set][$header] ?? null, array_slice(self::headers($path), 0, 10)));
		self::assertSame([(string)self::serial(self::today()), '0', 'No'], [$rows[$jefatura]['Fecha de ingreso'], $rows[$jefatura]['Servicio anterior (meses)'], $rows[$jefatura]['Turno']]);
		self::assertArrayNotHasKey($waiting, $rows, 'an account without a record has no row');

		$validations = self::validations($path);
		self::assertSame(['list', '"Estatuto APS,Honorarios / sin derecho"', true], $validations['Régimen']);
		self::assertSame(['list', '"Sí,No"', true], $validations['Turno']);
		[$type, $range, $stops] = $validations['Jefatura (cuenta)'];
		self::assertSame(['list', true], [$type, $stops]);
		self::assertMatchesRegularExpression('/^Instrucciones!\$D\$2:\$D\$(\d+)$/', $range);
		preg_match('/(\d+)$/', $range, $last);
		$choices = array_column(array_slice(self::cells($path, 'Instrucciones'), 1, (int)$last[1] - 1, true), 'D');
		self::assertContains($waiting, $choices, 'any account may be a Jefatura');
		self::assertContains($set, $choices);
	}

	public function testAnEmptyJefaturaStartsAsTheAdminOfThePersonsTeamGroupAndChangesNoRecordUntilGuardar(): void {
		[$admin, $other] = [self::person(), self::person()];
		$team = $this->teamGroup($admin);
		[$kept, $edited, $emptied, $set, $teamless] = array_map(static fn (): string => self::person(), range(1, 5));
		foreach ([$kept, $edited, $emptied, $set] as $uid) {
			self::joins($uid, $team);
		}
		self::completes(self::$officer, $set, ['jefatura' => $other]);
		$record = static fn (string $uid): array => self::ocs(self::$officer, 'GET', self::APP . "/people/$uid")['data']['person'];
		$before = $record($kept);

		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);

		self::assertSame([$kept => $admin, $set => $other, $teamless => null, $admin => null], self::jefaturas($path, $kept, $set, $teamless, $admin),
			'a record\'s own Jefatura stays, and nobody is offered as their own');
		self::assertStringContainsString('la planilla propone la de su sector o unidad', implode("\n", array_column(self::cells($path, 'Instrucciones'), 'A')));
		self::assertSame($before, $record($kept), 'the download writes nothing');
		self::assertSame([null, []], [$before['jefatura'], $before['cargos']], 'a Team group is no cargo');

		self::fill($path, [[$edited, ['Jefatura (cuenta)' => $other]], [$emptied, ['Jefatura (cuenta)' => '']]]);
		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame(201, $saved['status'], json_encode($saved['data']));
		self::assertEqualsCanonicalizing([[$kept, null], [$edited, null]],
			array_map(static fn (array $row): array => [$row['uid'], $row['reason']], $saved['data']['rows']));
		self::assertSame([$admin, $other, null], array_map(static fn (string $uid): ?string => $record($uid)['jefatura']['uid'] ?? null, [$kept, $edited, $emptied]));
	}

	public function testAJefaturaTheTeamGroupsLeaveInDoubtStartsEmpty(): void {
		[$admin, $second, $disabled] = [self::person(), self::person(), self::person()];
		[$led, $none, $shared, $off] = [$this->teamGroup($admin), $this->teamGroup(), $this->teamGroup($admin, $second), $this->teamGroup($disabled)];
		self::occ('user:disable', $disabled);
		[$one, $two, $noAdmin, $twoAdmins, $adminOff] = array_map(static fn (): string => self::person(), range(1, 5));
		foreach ([[$one, $led], [$two, $led], [$two, $none], [$noAdmin, $none], [$twoAdmins, $shared], [$adminOff, $off]] as [$uid, $team]) {
			self::joins($uid, $team);
		}

		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);

		self::assertSame([$one => $admin, $two => null, $noAdmin => null, $twoAdmins => null, $adminOff => null],
			self::jefaturas($path, $one, $two, $noAdmin, $twoAdmins, $adminOff));
	}

	public function testARoundTripPreviewsEachRecountAndSavesTheCorrectionsAndTypedBalancesOnlyOnGuardar(): void {
		$year = self::thisYear();
		[$jefatura, $veteran, $honorarios, $slashed, $leaving] = [self::person(), self::person(), self::person(), self::person(), self::person()];
		self::completes(self::$officer, $leaving, ['shift' => true, 'jefatura' => $jefatura]);
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, [
			// Sixteen years of service: 20 días hábiles of Annual leave this year (Ley 19.378 art. 18).
			[$veteran, ['Fecha de ingreso' => self::serial(($year - 16) . '-03-04'), 'Turno' => 'Sí',
				'Jefatura (cuenta)' => $jefatura, self::ANNUAL_LEAVE => 8, self::ADMINISTRATIVE_DAYS => 6, self::TRAINING => 4.5]],
			[$honorarios, ['Fecha de ingreso' => sprintf('10-06-%d', $year - 3),
				'Servicio anterior (meses)' => 26, 'Régimen' => 'Honorarios / sin derecho']],
			[$slashed, ['Fecha de ingreso' => sprintf('04/03/%d', $year - 5)]],
			[$leaving, ['Turno' => 'No', 'Jefatura (cuenta)' => '']],
		]);
		$before = self::ocs(self::$officer, 'GET', self::APP . "/people/$veteran")['data']['person'];

		$preview = self::upload(self::$officer, self::PREVIEW, $path);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		$rows = array_column($preview['data']['rows'], null, 'uid');
		self::assertEqualsCanonicalizing([$veteran, $honorarios, $slashed, $leaving], array_keys($rows), 'an unchanged row is left out');
		self::assertSame([null, null, null, null], array_column(array_values($rows), 'reason'));
		self::assertSame([['annualLeave', $year, 8.0], ['administrativeDay', $year, 6.0], ['training', $year, 4.5]],
			array_map(static fn (array $balance): array => [$balance['leaveType'], $balance['period'], (float)$balance['balance']], $rows[$veteran]['balances']));
		self::assertSame([[$year, 'annualLeave', 20.0], [$year, 'administrativeDay', 6.0]],
			array_map(static fn (array $line): array => [$line['year'], $line['leaveType'], (float)$line['days']], $rows[$veteran]['recount']));
		$after = self::ocs(self::$officer, 'GET', self::APP . "/people/$veteran")['data']['person'];
		self::assertSame([$before['startDate'], $before['shift'], $before['jefatura'], $before['movements'], $before['trail']],
			[$after['startDate'], $after['shift'], $after['jefatura'], $after['movements'], $after['trail']], 'nothing is written before «Guardar»');

		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame(201, $saved['status'], json_encode($saved['data']));
		self::assertSame(4, $saved['data']['saved']);
		$byUid = static fn (string $uid): array => self::ocs(self::$officer, 'GET', self::APP . '/people/' . $uid)['data']['person'];
		$person = $byUid($veteran);
		self::assertSame([true, ($year - 16) . '-03-04', 0, true, $jefatura, 'estatutoAps'],
			[$person['complete'], $person['startDate'], $person['priorMonths'], $person['shift'], $person['jefatura']['uid'], $person['regime']]);
		$steps = array_column($person['trail'], 'reason', 'kind');
		self::assertSame(['startDate' => 'Carga inicial', 'shift' => null, 'jefatura' => null, 'default' => null],
			array_replace(['startDate' => null, 'shift' => null, 'jefatura' => null, 'default' => null], $steps));
		$balances = array_column($person['days']['balances'], 'balance', 'leaveType');
		self::assertSame([8.0, 6.0, 4.5], [(float)$balances['annualLeave'], (float)$balances['administrativeDay'], (float)$balances['training']]);
		$loaded = self::movements($veteran, 'kind', 'initialLoad');
		self::assertEqualsCanonicalizing([['annualLeave', -12.0], ['training', -0.5]],
			array_map(static fn (array $movement): array => [$movement['leaveType'], (float)$movement['quantity']], $loaded),
			'a typed Balance equal to the corrected record\'s writes no Movement');
		self::assertSame([self::today(), self::$officer, null], [$loaded[0]['date'], $loaded[0]['actor']['uid'], $loaded[0]['ruleVersion']]);
		self::assertStringStartsWith('Carga inicial', $loaded[0]['reason']);

		$other = $byUid($honorarios);
		self::assertSame([sprintf('%d-06-10', $year - 3), 26, 'honorarios', [['regime' => 'honorarios', 'from' => sprintf('%d-06-10', $year - 3)]]],
			[$other['startDate'], $other['priorMonths'], $other['regime'], $other['regimes']]);
		self::assertSame(['Carga inicial', 'Carga inicial', 'Carga inicial'], array_column(array_filter($other['trail'],
			static fn (array $step): bool => in_array($step['kind'], ['startDate', 'priorService', 'regime'], true)), 'reason'));
		self::assertSame(sprintf('%d-03-04', $year - 5), $byUid($slashed)['startDate']);
		self::assertSame([], self::movements($jefatura, 'kind', 'initialLoad'), 'its row is unchanged');

		self::assertSame([false, null], [$byUid($leaving)['shift'], $byUid($leaving)['jefatura']], 'No and an empty Jefatura are changes too');

		$again = self::upload(self::$officer, self::LOAD, self::saved(self::download(self::$officer, self::TEMPLATE)['body']));
		self::assertSame([201, ['rows' => [], 'saved' => 0]], self::answer($again), 'a template uploaded as downloaded changes nothing');
	}

	public function testARowThatChangesTheJefaturaNamesTheOneBeforeAndTheOneGuardarWrites(): void {
		[$old, $new, $admin] = [self::person(), self::person(), self::person()];
		$account = static fn (string $uid, string $name): array => ['uid' => $uid, 'name' => self::renames($uid, $name)];
		[$before, $after, $proposal] = [$account($old, 'Ana Rojas'), $account($new, 'Berta Soto'), $account($admin, 'Carla Vera')];
		[$proposed, $assigned, $replaced, $removed, $sameJefatura, $noAccount, $badBalance, $recordless] = array_map(static fn (): string => self::person(), range(1, 8));
		self::joins($proposed, $this->teamGroup($admin));
		foreach ([$replaced, $removed, $sameJefatura, $badBalance] as $uid) {
			self::completes(self::$officer, $uid, ['jefatura' => $old]);
		}
		[$waiting] = self::withoutRecord(1);
		$nobody = self::nobody();
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, [
			[$assigned, ['Jefatura (cuenta)' => $new]],
			[$replaced, ['Jefatura (cuenta)' => $new]],
			[$removed, ['Jefatura (cuenta)' => '']],
			[$sameJefatura, ['Turno' => 'Sí']],
			[$badBalance, ['Jefatura (cuenta)' => $new, self::ANNUAL_LEAVE => -1]],
			// Both Jefaturas have a row of their own in the sheet: one an account without a record, the other no account.
			[$waiting, ['Turno' => 'Sí']],
			[$recordless, ['Jefatura (cuenta)' => $waiting]],
			[$nobody, ['Turno' => 'Sí']],
			[$noAccount, ['Jefatura (cuenta)' => $nobody]],
		]);
		$expected = [
			$proposed => ['before' => null, 'after' => $proposal],
			$assigned => ['before' => null, 'after' => $after],
			$replaced => ['before' => $before, 'after' => $after],
			$removed => ['before' => $before, 'after' => null],
			$recordless => ['before' => null, 'after' => ['uid' => $waiting, 'name' => $waiting]],
			$sameJefatura => null, $badBalance => null, $waiting => null, $nobody => null, $noAccount => null,
		];

		$preview = self::upload(self::$officer, self::PREVIEW, $path);
		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame([200, 201], [$preview['status'], $saved['status']], json_encode($saved['data']));
		foreach ([$preview['data']['rows'], $saved['data']['rows']] as $rows) {
			$rows = array_column($rows, null, 'uid');
			self::assertSame($expected, array_map(static fn (string $uid): mixed => $rows[$uid]['jefatura'], array_combine(array_keys($expected), array_keys($expected))));
			self::assertSame([null, 'Esa jefatura no es una cuenta del establecimiento.'], [$rows[$sameJefatura]['reason'], $rows[$noAccount]['reason']]);
		}
		foreach (array_filter($expected) as $uid => $change) {
			self::assertSame($change['after'], self::recordOf(self::$officer, $uid)['jefatura'], 'the record holds the Jefatura the preview named');
		}
	}

	public function testABalanceLeftAsTheSheetWroteItTakesTheRecount(): void {
		$year = self::thisYear();
		$staff = self::person();
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		// Four years of service: 15 días hábiles of Annual leave this year (Ley 19.378 art. 18).
		self::fill($path, [[$staff, ['Fecha de ingreso' => self::serial(($year - 4) . '-03-04')]]]);

		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame([201, 1, []], [$saved['status'], $saved['data']['saved'], $saved['data']['rows'][0]['balances']], json_encode($saved['data']));
		self::assertSame(15.0, (float)self::balance($staff, 'annualLeave')['balance']);
		self::assertSame([], self::movements($staff, 'kind', 'initialLoad'));
	}

	public function testAnnualLeaveAccumulatedLastYearLoadsIntoThatPeriodBesideThisYears(): void {
		$year = self::thisYear();
		$person = self::person();
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, [self::fourYearsRow($person, $year)]);

		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame([201, 1, null], [$saved['status'], $saved['data']['saved'], $saved['data']['rows'][0]['reason']], json_encode($saved['data']));
		self::assertSame([['annualLeave', $year, 15.0], ['annualLeave', $year - 1, 6.5]],
			array_map(static fn (array $balance): array => [$balance['leaveType'], $balance['period'], (float)$balance['balance']], $saved['data']['rows'][0]['balances']));
		self::assertSame([[$year - 1, 6.5], [$year, 15]], self::periods(self::$officer, 'annualLeave', $person), 'the accumulated Annual leave keeps its own period, oldest first');
		self::assertSame([['annualLeave', $year - 1, self::today(), 6.5]],
			array_map(static fn (array $movement): array => [$movement['leaveType'], $movement['period'], $movement['date'], (float)$movement['quantity']], self::movements($person, 'kind', 'initialLoad')),
			'one «Carga inicial» Movement, dated today, sets the previous period; this year\'s typed Balance is what the corrected record grants');
	}

	public function testEachRefusedRowCarriesItsReasonAndIsNotSaved(): void {
		$year = self::thisYear();
		$start = self::serial(($year - 4) . '-03-04');
		$good = static fn (array $change = []): array => array_replace(['Fecha de ingreso' => $start], $change);
		$fresh = array_map(static fn (): string => self::person(), range(1, 18));
		[$twice, $self, $century] = [array_pop($fresh), array_pop($fresh), array_pop($fresh)];
		// A record with two Regime lines: its Regime is changed in its sidebar, its other columns here.
		$lined = self::person();
		self::completes(self::$officer, $lined);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::APP . "/people/$lined/regimes",
			['regime' => 'honorarios', 'from' => self::today(), 'reason' => 'Cambio de contrato.'])['status']);
		$shifted = self::person();
		self::completes(self::$officer, $shifted);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::APP . "/people/$shifted/regimes",
			['regime' => 'honorarios', 'from' => self::today(), 'reason' => 'Cambio de contrato.'])['status']);
		[$waiting] = self::withoutRecord(1);
		$cases = [
			[$twice, $good(), null],
			[$twice, $good(), 'Esta cuenta ya viene en una fila anterior de la planilla.'],
			[$lined, ['Régimen' => 'Estatuto APS'], self::SEVERAL_REGIMES],
			[$shifted, ['Turno' => 'Sí'], null],
			[$century, ['Servicio anterior (meses)' => 1200], null],
			[$waiting, ['Turno' => 'Sí'], self::NOT_READY],
			[self::nobody(), ['Turno' => 'Sí'], 'No encontramos esa cuenta.'],
			['', ['Turno' => 'Sí'], 'No encontramos esa cuenta.'],
			[array_pop($fresh), $good(['Fecha de ingreso' => '']), 'Elige la fecha de ingreso.'],
			[array_pop($fresh), $good(['Fecha de ingreso' => '31-02-2020']), 'Elige la fecha de ingreso.'],
			[array_pop($fresh), $good(['Servicio anterior (meses)' => 'tres']), 'El servicio público anterior va en meses: un número entero desde 0.'],
			[array_pop($fresh), $good(['Servicio anterior (meses)' => 1234567890]), 'El servicio público anterior va en meses: un número entero desde 0.'],
			[array_pop($fresh), $good(['Servicio anterior (meses)' => 1201]), 'El servicio público anterior va en a lo más 1200 meses.'],
			[array_pop($fresh), $good(['Jefatura (cuenta)' => self::nobody()]), 'Esa jefatura no es una cuenta del establecimiento.'],
			[$self, $good(['Jefatura (cuenta)' => $self]), 'Una persona no puede ser su propia jefatura.'],
			[array_pop($fresh), $good(['Régimen' => 'Contrata']), 'Elige el régimen: Estatuto APS u Honorarios / sin derecho.'],
			[array_pop($fresh), $good(['Turno' => 'Quizás']), self::SHIFT_KIND],
			// Four years of service: 15 días hábiles of Annual leave this year, and last year.
			[array_pop($fresh), $good([self::ANNUAL_LEAVE => 15.5]), sprintf(self::BALANCE, 'Feriado legal', $year, '15')],
			[array_pop($fresh), $good([self::ANNUAL_LEAVE => 7.3]), sprintf(self::BALANCE, 'Feriado legal', $year, '15')],
			[array_pop($fresh), $good([self::ANNUAL_LEAVE => -1]), sprintf(self::BALANCE, 'Feriado legal', $year, '15')],
			[array_pop($fresh), $good([self::ANNUAL_LEAVE => 'ocho']), sprintf(self::BALANCE, 'Feriado legal', $year, '15')],
			[array_pop($fresh), $good(['Régimen' => 'Honorarios / sin derecho', self::ADMINISTRATIVE_DAYS => 1]), sprintf(self::BALANCE, 'Días administrativos', $year, '0')],
			[array_pop($fresh), $good([sprintf(self::ACCUMULATED, $year - 1) => 15.5]), sprintf(self::BALANCE, 'Feriado legal', $year - 1, '15')],
			// Joined last July: their first year of service ends this year, so last year granted no Annual leave.
			[array_pop($fresh), ['Fecha de ingreso' => self::serial(($year - 1) . '-07-01'), sprintf(self::ACCUMULATED, $year - 1) => 1],
				sprintf(self::BALANCE, 'Feriado legal', $year - 1, '0')],
		];
		self::assertSame([], $fresh, 'every account made has its case');
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, array_map(static fn (array $case): array => [$case[0], $case[1]], $cases));
		$expected = array_map(static fn (array $case): array => [$case[0], $case[2]], $cases);

		$preview = self::upload(self::$officer, self::PREVIEW, $path);
		$saved = self::upload(self::$officer, self::LOAD, $path);

		self::assertSame([200, 201], [$preview['status'], $saved['status']], json_encode($saved['data']));
		foreach ([$preview['data']['rows'], $saved['data']['rows']] as $rows) {
			self::assertEqualsCanonicalizing($expected, array_map(static fn (array $row): array => [$row['uid'], $row['reason']], $rows));
		}
		self::assertSame(3, $saved['data']['saved']);
		foreach ($cases as [$uid, , $reason]) {
			if ($reason !== null && !in_array($uid, ['', $twice, $lined, $waiting], true) && !str_starts_with($uid, 'nobody-')) {
				self::assertSame(self::today(), self::ocs(self::$officer, 'GET', self::APP . "/people/$uid")['data']['person']['startDate'], "$uid's row was refused, so its record stays as it was");
			}
		}
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::APP . "/people/$waiting")['status'], 'the load makes no record');
		$person = self::ocs(self::$officer, 'GET', self::APP . "/people/$shifted")['data']['person'];
		self::assertSame([true, 2], [$person['shift'], count($person['regimes'])]);
		self::assertSame(1200, self::ocs(self::$officer, 'GET', self::APP . "/people/$century")['data']['person']['priorMonths']);
	}

	/** @return array<string, array{string, string}> each workbook the load cannot read, through each route that reads one */
	public static function unreadable(): array {
		$faults = ['no file' => 'none', 'not a workbook' => 'text', 'over 5 MB' => 'heavy', 'inflates past 20 MB' => 'bomb',
			'no «Personas» sheet' => 'sheet', 'a header missing' => 'header', 'over 2000 filled rows' => 'rows',
			'a sheet past its declared size' => 'long sheet', 'shared strings past their declared size' => 'long strings', 'a part declared empty' => 'empty part'];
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
			'header' => self::edited(self::download(self::$officer, self::TEMPLATE)['body'], 'xl/worksheets/sheet1.xml', '>Fecha de ingreso</t>', '>Ingreso</t>'),
			'rows' => self::tooManyRows(self::download(self::$officer, self::TEMPLATE)['body'], self::SHEET),
			'long sheet' => self::declaring('xl/worksheets/sheet1.xml', 0.5),
			'long strings' => self::declaring('xl/sharedStrings.xml', 0.5),
			'empty part' => self::declaring('xl/workbook.xml', 0),
		};
		$reason = match ($fault) {
			'none' => 'Elige la planilla de la carga inicial para subirla.',
			'text', 'long sheet', 'long strings', 'empty part' => 'El archivo no es una planilla Excel (.xlsx).',
			'heavy' => 'La planilla pesa más de 5 MB.',
			'bomb' => 'La planilla es demasiado grande para leerla (más de 20 MB descomprimida).',
			'sheet' => 'La planilla no trae la hoja «Personas»: descarga la plantilla y complétala.',
			'header' => 'La hoja «Personas» no trae la columna «Fecha de ingreso»: descarga la plantilla y complétala.',
			'rows' => 'La hoja «Personas» trae más de 2000 filas completadas.',
		};

		self::assertSame([422, ['message' => $reason]], self::answer(self::upload(self::$officer, $route, $file)));
	}

	/** @return array<string, array{int, string}> the empty rows before the sheet's last possible row, and that row's last cell */
	public static function sprawling(): array {
		return ['a cell at the farthest reference' => [0, '<c r="XFD1048576"><v>1</v></c>'], '18 MB of empty rows, under the 20 MB limit' => [3_000_000, '']];
	}

	/**
	 * @dataProvider sprawling
	 */
	public function testAWorkbookThatReachesFarIsRead(int $emptyRows, string $lastCell): void {
		$path = self::edited(self::download(self::$officer, self::TEMPLATE)['body'], 'xl/worksheets/sheet1.xml', '</sheetData>', str_repeat('<row/>', $emptyRows)
			. '<row r="1048576"><c r="A1048576" t="inlineStr"><is><t>nobody</t></is></c><c r="D1048576"><v>1</v></c>' . $lastCell . '</row></sheetData>');

		$answer = self::upload(self::$officer, self::PREVIEW, $path);

		self::assertSame(200, $answer['status']);
		self::assertSame('nobody', array_column($answer['data']['rows'], 'uid', 'row')[1048576] ?? null);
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

	/** The template with a row filled, in a file whose zip declares for $part only $share of the bytes it inflates to. */
	private static function declaring(string $part, float $share): string {
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, [['nobody', ['Régimen' => 'Estatuto APS']]]);
		$zip = self::zip($path);
		$size = (int)($zip->statName($part)['size'] * $share);
		$zip->close();
		$bytes = (string)file_get_contents($path);
		// A name's last mention is in the central directory, 22 bytes after its entry's declared size.
		file_put_contents($path, substr_replace($bytes, pack('V', $size), (int)strrpos($bytes, $part) - 22, 4));
		$zip = self::zip($path);
		self::assertSame($size, $zip->statName($part)['size']);
		$zip->close();
		return $path;
	}

	/** @return array<string, ?string> each account's «Jefatura (cuenta)» in the template, null when its cell is empty */
	private static function jefaturas(string $path, string ...$accounts): array {
		$rows = self::byColumn($path, self::SHEET, self::ACCOUNT);
		return array_combine($accounts, array_map(static fn (string $uid): ?string => $rows[$uid]['Jefatura (cuenta)'] ?? null, $accounts));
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
