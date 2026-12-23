<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * Corrections and the Recount (recursos-humanos#18; ADR 0001): HR corrects a Balance with a
 * reason as a new Movement, and corrects a start date, prior public service (#116) or a Regime through a Recount that previews
 * each year's difference before it writes the correcting Movements, without notifications.
 */
class RecountTest extends SeamTestCase {
	use Workbooks;

	private const HR = 'role-recursos-humanos';
	private const REASON = 'Certificado de relación de servicios del Servicio de Salud.';

	private static string $officer;
	private static int $year;
	/** Loaded with last year's Annual leave, four years of service: its start date is previewed only. */
	private static string $previewed;
	/** Loaded like $previewed: its start date is corrected. */
	private static string $corrected;
	/** Loaded like $previewed: its prior public service is corrected. */
	private static string $priorCorrected;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
		self::$year = self::thisYear();
		[self::$previewed, self::$corrected, self::$priorCorrected] = [self::person(), self::person(), self::person()];
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, [self::fourYearsRow(self::$previewed, self::$year), self::fourYearsRow(self::$corrected, self::$year), self::fourYearsRow(self::$priorCorrected, self::$year)]);
		$saved = self::upload(self::$officer, self::LOAD, $path);
		self::assertSame([201, 3], [$saved['status'], $saved['data']['saved']], json_encode($saved['data']));
	}

	public function testAStartDateFifteenYearsEarlierPreviewsEachYearsDifferenceAndWritesNothing(): void {
		$before = self::ocs(self::$officer, 'GET', self::APP . '/people/' . self::$previewed)['data']['person'];

		$preview = self::ocs(self::$officer, 'GET', self::APP . '/people/' . self::$previewed . '/start-date/recount?startDate=' . self::fifteenYearsEarlier());

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		// Two years of service last year and three this year are 15 días hábiles; seventeen and eighteen are 20 (Ley 19.378 art. 18).
		self::assertSame([
			['year' => self::$year - 1, 'leaveType' => 'annualLeave', 'leaveTypeTitle' => 'Feriado legal', 'measure' => 'days', 'days' => 5, 'closed' => false],
			['year' => self::$year, 'leaveType' => 'annualLeave', 'leaveTypeTitle' => 'Feriado legal', 'measure' => 'days', 'days' => 5, 'closed' => false],
		], $preview['data']['recount']);
		$after = self::ocs(self::$officer, 'GET', self::APP . '/people/' . self::$previewed)['data']['person'];
		self::assertSame([$before['startDate'], $before['movements'], $before['trail']], [$after['startDate'], $after['movements'], $after['trail']], 'a preview writes nothing');
	}

	public function testConfirmingAStartDateWritesEachYearsDifferenceWithTheReasonAndNotifiesNobody(): void {
		$start = self::fifteenYearsEarlier();

		$answer = self::ocs(self::$officer, 'POST', self::APP . '/people/' . self::$corrected . '/start-date', ['startDate' => $start, 'reason' => self::REASON]);

		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		$person = $answer['data']['person'];
		self::assertSame($start, $person['startDate']);
		self::assertSame([[self::$year - 1, self::today(), 5], [self::$year, self::today(), 5]], self::corrections($person['movements']),
			'each dated today, last year\'s in its own period');
		$reason = 'Recálculo por la fecha de ingreso corregida: ' . self::REASON;
		foreach (array_filter($person['movements'], static fn (array $movement): bool => $movement['kind'] === 'correction') as $movement) {
			self::assertSame([self::$officer, $reason], [$movement['actor']['uid'], $movement['reason']]);
		}
		self::assertSame(['kind' => 'startDate', 'startDate' => $start, 'reason' => self::REASON],
			array_intersect_key($person['trail'][0], ['kind' => 0, 'startDate' => 0, 'reason' => 0]), 'the record\'s trail keeps who corrected it and why');
		self::assertSame([[self::$year - 1, 11.5], [self::$year, 20]], self::periods(self::$corrected, 'annualLeave'), 'the person reads their Balances with the differences');
		self::assertSame([], self::appNotifications(self::$corrected), 'a correction notifies nobody');
	}

	public function testAPriorServiceCorrectionPreviewsEachYearsDifferenceAndConfirmingWritesIt(): void {
		$staff = self::$priorCorrected;
		$path = self::APP . "/people/$staff/prior-service";
		$before = self::ocs(self::$officer, 'GET', self::APP . "/people/$staff")['data']['person'];

		$preview = self::ocs(self::$officer, 'GET', "$path/recount?priorMonths=180");

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		// Fifteen more years of prior service: 15 días hábiles become 20 (Ley 19.378 art. 18).
		self::assertSame([
			['year' => self::$year - 1, 'leaveType' => 'annualLeave', 'leaveTypeTitle' => 'Feriado legal', 'measure' => 'days', 'days' => 5, 'closed' => false],
			['year' => self::$year, 'leaveType' => 'annualLeave', 'leaveTypeTitle' => 'Feriado legal', 'measure' => 'days', 'days' => 5, 'closed' => false],
		], $preview['data']['recount']);
		$previewed = self::ocs(self::$officer, 'GET', self::APP . "/people/$staff")['data']['person'];
		self::assertSame([0, $before['movements'], $before['trail']], [$previewed['priorMonths'], $previewed['movements'], $previewed['trail']], 'a preview writes nothing');

		$answer = self::ocs(self::$officer, 'POST', $path, ['priorMonths' => 180, 'reason' => self::REASON]);

		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		$person = $answer['data']['person'];
		self::assertSame([180, $before['days']['serviceMonths'] + 180], [$person['priorMonths'], $person['days']['serviceMonths']]);
		self::assertSame([[self::$year - 1, self::today(), 5], [self::$year, self::today(), 5]], self::corrections($person['movements']),
			'each dated today, last year\'s in its own period');
		foreach (array_filter($person['movements'], static fn (array $movement): bool => $movement['kind'] === 'correction') as $movement) {
			self::assertSame([self::$officer, 'Recálculo por el servicio público anterior corregido: ' . self::REASON], [$movement['actor']['uid'], $movement['reason']]);
		}
		self::assertSame(['kind' => 'priorService', 'priorMonths' => 180, 'reason' => self::REASON],
			array_intersect_key($person['trail'][0], ['kind' => 0, 'priorMonths' => 0, 'reason' => 0]), 'the record\'s trail keeps who corrected it and why');
		self::assertSame([[self::$year - 1, 11.5], [self::$year, 20]], self::periods($staff, 'annualLeave'), 'the person reads their Balances with the differences');
		self::assertSame([], self::appNotifications($staff), 'a correction notifies nobody');
	}

	public function testAPriorServiceCorrectionIsRefusedWithTheReason(): void {
		$staff = self::staff(self::$officer);
		$path = self::APP . "/people/$staff/prior-service";
		$post = static fn (int|float $months, string $reason = 'Corrección.'): array => self::ocs(self::$officer, 'POST', $path, ['priorMonths' => $months, 'reason' => $reason]);

		$answers = [
			'negative' => $post(-1),
			'not whole' => $post(1.5),
			'more than a hundred years' => $post(1201),
			'the same' => $post(26),
			'no reason' => $post(27, ' '),
			'a reason too long' => $post(27, str_repeat('a', 1001)),
			'a preview of negative months' => self::ocs(self::$officer, 'GET', "$path/recount?priorMonths=-1"),
			'a preview of part of a month' => self::ocs(self::$officer, 'GET', "$path/recount?priorMonths=1.5"),
			'a preview of the same' => self::ocs(self::$officer, 'GET', "$path/recount?priorMonths=26"),
		];

		$whole = 'El servicio público anterior va en meses: un número entero desde 0.';
		$same = 'Ese ya es su servicio público anterior.';
		self::assertSame([
			'negative' => [422, $whole],
			'not whole' => [422, $whole],
			'more than a hundred years' => [422, 'El servicio público anterior va en a lo más 1200 meses.'],
			'the same' => [422, $same],
			'no reason' => [422, 'Escribe el motivo: queda en el recorrido de la ficha.'],
			'a reason too long' => [422, 'El motivo va en a lo más 1000 caracteres.'],
			'a preview of negative months' => [422, $whole],
			'a preview of part of a month' => [422, $whole],
			'a preview of the same' => [422, $same],
		], array_map(static fn (array $answer): array => [$answer['status'], $answer['data']['message'] ?? null], $answers));
		self::assertSame(200, self::ocs(self::$officer, 'GET', "$path/recount?priorMonths=1200")['status'], 'a hundred years is counted');
		self::assertSame(26, self::ocs(self::$officer, 'GET', self::APP . "/people/$staff")['data']['person']['priorMonths']);
		self::assertSame(0, self::ocs(self::$officer, 'POST', $path, ['priorMonths' => 0, 'reason' => 'Corrección.'])['data']['person']['priorMonths'], 'none is a number of months');
	}

	public function testARegimeChangeBackToJanuaryPreviewsItsRecountAndTheChangeTakesTheGrantsBack(): void {
		$staff = self::staff(self::$officer);
		$change = ['regime' => 'honorarios', 'from' => self::$year . '-01-01'];

		$preview = self::ocs(self::$officer, 'GET', self::APP . "/people/$staff/regimes/recount?" . http_build_query($change));
		$movementsBefore = self::ocs(self::$officer, 'GET', self::APP . "/people/$staff")['data']['person']['movements'];
		$answer = self::ocs(self::$officer, 'POST', self::APP . "/people/$staff/regimes", $change + ['reason' => 'Contrato a honorarios desde enero, no en planta.']);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([[self::$year, 'annualLeave', -15], [self::$year, 'administrativeDay', -6], [self::$year, 'training', -5]],
			self::legalLines($preview['data']['recount']));
		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		self::assertCount(count($movementsBefore) + count($preview['data']['recount']), $answer['data']['person']['movements'], 'the change writes what its preview showed');
		self::assertSame([0, 0, 0], self::legal(array_column($answer['data']['person']['days']['balances'], 'balance')));
		self::assertSame([], self::appNotifications($staff));
	}

	public function testARegimeChangeDatedLastYearPreviewsLastYearsDifferenceToo(): void {
		$preview = self::ocs(self::$officer, 'GET', self::APP . '/people/' . self::$previewed . '/regimes/recount?'
			. http_build_query(['regime' => 'honorarios', 'from' => (self::$year - 1) . '-01-01']));

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		$last = self::$year - 1;
		self::assertSame([[$last, 'annualLeave', -15], [$last, 'administrativeDay', -6], [$last, 'training', -5],
			[self::$year, 'annualLeave', -15], [self::$year, 'administrativeDay', -6], [self::$year, 'training', -5]], self::legalLines($preview['data']['recount']));
	}

	public function testABalanceCorrectionIsAMovementWithItsReasonInThePersonsTrail(): void {
		$staff = self::staff(self::$officer);

		$answer = self::ocs(self::$officer, 'POST', self::APP . "/people/$staff/corrections",
			['leaveType' => 'administrativeDay', 'period' => self::$year, 'days' => -1.5, 'reason' => 'Día y medio tomado antes de la app, folio en papel 112.']);

		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		$corrections = self::movements($staff, 'kind', 'correction');
		self::assertSame([['administrativeDay', self::$year, self::today(), -1.5, self::$officer, 'Día y medio tomado antes de la app, folio en papel 112.']],
			array_map(static fn (array $movement): array => [$movement['leaveType'], $movement['period'], $movement['date'], $movement['quantity'], $movement['actor']['uid'], $movement['reason']], $corrections),
			'the person reads it in their own Movements');
		self::assertSame(4.5, self::balance($staff, 'administrativeDay')['balance']);
		self::assertSame([], self::appNotifications($staff), 'a correction notifies nobody');
	}

	/**
	 * @return iterable<string, array{array<string, mixed>, int, string}>
	 */
	public static function wrongCorrections(): iterable {
		$year = self::thisYear();
		yield 'no reason' => [['reason' => '  '], 422, 'Escribe el motivo de la corrección: queda en sus movimientos.'];
		yield 'a reason too long' => [['reason' => str_repeat('a', 1001)], 422, 'El motivo va en a lo más 1000 caracteres.'];
		yield 'no days' => [['days' => 0], 422, 'Los días van de -366 a 366, sin 0, en días enteros o medios días.'];
		yield 'not a half step' => [['days' => 0.3], 422, 'Los días van de -366 a 366, sin 0, en días enteros o medios días.'];
		yield 'above a year' => [['days' => 366.5], 422, 'Los días van de -366 a 366, sin 0, en días enteros o medios días.'];
		yield 'below a year' => [['days' => -366.5], 422, 'Los días van de -366 a 366, sin 0, en días enteros o medios días.'];
		yield 'an unknown Leave type' => [['leaveType' => 'vacaciones'], 422, 'Elige un tipo de permiso con saldo.'];
		yield 'a Leave type without a Balance' => [['leaveType' => 'unpaidLeave'], 422, 'Elige un tipo de permiso con saldo.'];
		yield 'a period after this year' => [['period' => $year + 1], 422, sprintf('Elige un periodo desde el año de ingreso hasta %d.', $year)];
		yield 'a period before the start date' => [['period' => 2018], 422, sprintf('Elige un periodo desde el año de ingreso hasta %d.', $year)];
	}

	/**
	 * @param array<string, mixed> $change
	 * @dataProvider wrongCorrections
	 */
	public function testABalanceCorrectionIsRefusedWithTheReason(array $change, int $status, string $message): void {
		$staff = self::staff(self::$officer);
		$before = self::ocs(self::$officer, 'GET', self::APP . "/people/$staff")['data']['person']['movements'];

		$answer = self::ocs(self::$officer, 'POST', self::APP . "/people/$staff/corrections",
			array_replace(['leaveType' => 'annualLeave', 'period' => self::$year, 'days' => 1, 'reason' => 'Corrección.'], $change));

		self::assertSame([$status, $message], [$answer['status'], $answer['data']['message'] ?? null]);
		self::assertSame($before, self::ocs(self::$officer, 'GET', self::APP . "/people/$staff")['data']['person']['movements']);
	}

	public function testAnHourBalanceIsCorrectedInHoursUpToAYearsHours(): void {
		$staff = self::staff(self::$officer);
		$type = self::adds(self::$officer, ['name' => 'Horas de compensación ' . bin2hex(random_bytes(2)), 'measure' => 'hours', 'perYear' => 16])['data']['localLeaveType']['id'];
		$path = self::APP . "/people/$staff/corrections";

		$above = self::ocs(self::$officer, 'POST', $path, ['leaveType' => $type, 'period' => self::$year, 'days' => 8784.5, 'reason' => 'Corrección.']);
		$corrected = self::ocs(self::$officer, 'POST', $path, ['leaveType' => $type, 'period' => self::$year, 'days' => 2.5, 'reason' => 'Horas trabajadas en campaña de vacunación.']);

		self::assertSame([422, 'Las horas van de -8784 a 8784, sin 0, en horas enteras o medias horas.'], [$above['status'], $above['data']['message']]);
		self::assertSame(201, $corrected['status'], json_encode($corrected['data']));
		self::assertSame(18.5, self::balance($staff, $type)['balance']);
	}

	public function testAStartDateCorrectionIsRefusedWithTheReason(): void {
		$staff = self::staff(self::$officer);
		$path = self::APP . "/people/$staff/start-date";

		$answers = [
			'not a day' => self::ocs(self::$officer, 'POST', $path, ['startDate' => '2019-02-30', 'reason' => 'Corrección.']),
			'the same day' => self::ocs(self::$officer, 'POST', $path, ['startDate' => '2019-03-04', 'reason' => 'Corrección.']),
			'no reason' => self::ocs(self::$officer, 'POST', $path, ['startDate' => '2019-03-01', 'reason' => ' ']),
			'a reason too long' => self::ocs(self::$officer, 'POST', $path, ['startDate' => '2019-03-01', 'reason' => str_repeat('a', 1001)]),
			'a preview of no day' => self::ocs(self::$officer, 'GET', "$path/recount?startDate=2019-02-30"),
			'a preview of the same day' => self::ocs(self::$officer, 'GET', "$path/recount?startDate=2019-03-04"),
		];

		self::assertSame([
			'not a day' => [422, 'Elige la fecha de ingreso.'],
			'the same day' => [422, 'Esa ya es su fecha de ingreso.'],
			'no reason' => [422, 'Escribe el motivo: queda en el recorrido de la ficha.'],
			'a reason too long' => [422, 'El motivo va en a lo más 1000 caracteres.'],
			'a preview of no day' => [422, 'Elige la fecha de ingreso.'],
			'a preview of the same day' => [422, 'Esa ya es su fecha de ingreso.'],
		], array_map(static fn (array $answer): array => [$answer['status'], $answer['data']['message'] ?? null], $answers));
		self::assertSame('2019-03-04', self::ocs(self::$officer, 'GET', self::APP . "/people/$staff")['data']['person']['startDate']);
	}

	public function testARegimeChangeAndItsPreviewAreRefusedWithTheReason(): void {
		$staff = self::staff(self::$officer);
		self::ocs(self::$officer, 'POST', self::APP . "/people/$staff/regimes", ['regime' => 'honorarios', 'from' => self::$year . '-06-01', 'reason' => 'Cambio de contrato.']);
		$preview = static fn (string $regime, string $from): array => self::ocs(self::$officer, 'GET', self::APP . "/people/$staff/regimes/recount?" . http_build_query(['regime' => $regime, 'from' => $from]));

		$answers = [
			'a reason too long' => self::ocs(self::$officer, 'POST', self::APP . "/people/$staff/regimes", ['regime' => 'honorarios', 'from' => self::$year . '-01-01', 'reason' => str_repeat('a', 1001)]),
			'a preview of no Regime' => $preview('contrata', self::$year . '-01-01'),
			'a preview of no day' => $preview('honorarios', self::$year . '-02-30'),
			'a preview of the same Regime' => $preview('estatutoAps', self::$year . '-01-01'),
			'a preview on a line\'s date' => $preview('estatutoAps', self::$year . '-06-01'),
			'a preview before the first line' => $preview('honorarios', '2019-03-03'),
		];

		self::assertSame([
			'a reason too long' => [422, 'El motivo va en a lo más 1000 caracteres.'],
			'a preview of no Regime' => [422, 'Elige el régimen: Estatuto APS u Honorarios / sin derecho.'],
			'a preview of no day' => [422, 'Elige la fecha desde la que rige el régimen.'],
			'a preview of the same Regime' => [422, 'Ese ya es su régimen en esa fecha.'],
			'a preview on a line\'s date' => [422, 'Ya hay un régimen desde esa fecha.'],
			'a preview before the first line' => [422, 'Esa fecha es anterior al primer régimen de la ficha.'],
		], array_map(static fn (array $answer): array => [$answer['status'], $answer['data']['message'] ?? null], $answers));
		self::assertCount(2, self::ocs(self::$officer, 'GET', self::APP . "/people/$staff")['data']['person']['regimes']);
	}

	public function testOnlyHrCorrectsAndPreviewsAndNobodyReachesAnUnknownAccount(): void {
		$staff = self::staff(self::$officer);
		$unknown = self::nobody();
		$calls = static fn (string $staff): array => [
			['GET', self::APP . "/people/$staff/start-date/recount?startDate=2018-03-04", null],
			['POST', self::APP . "/people/$staff/start-date", ['startDate' => '2018-03-04', 'reason' => 'Corrección.']],
			['GET', self::APP . "/people/$staff/prior-service/recount?priorMonths=12", null],
			['POST', self::APP . "/people/$staff/prior-service", ['priorMonths' => 12, 'reason' => 'Corrección.']],
			['GET', self::APP . "/people/$staff/regimes/recount?regime=honorarios&from=" . self::$year . '-01-01', null],
			['POST', self::APP . "/people/$staff/corrections", ['leaveType' => 'annualLeave', 'period' => self::$year, 'days' => 1, 'reason' => 'Corrección.']],
		];

		foreach ($calls($staff) as [$method, $path, $body]) {
			$answer = self::ocs($staff, $method, $path, $body);
			self::assertSame([403, 'Solo Recursos Humanos cambia las fichas del personal.'], [$answer['status'], $answer['data']['message']], "$method $path");
		}
		foreach ($calls($unknown) as [$method, $path, $body]) {
			$answer = self::ocs(self::$officer, $method, $path, $body);
			self::assertSame([404, 'No encontramos a esa persona.'], [$answer['status'], $answer['data']['message']], "$method $path");
		}
		$person = self::ocs(self::$officer, 'GET', self::APP . "/people/$staff")['data']['person'];
		self::assertSame(['2019-03-04', 26], [$person['startDate'], $person['priorMonths']]);
	}

	/**
	 * @param list<array<string, mixed>> $movements
	 * @return list<array{int, string, int|float}> each correction's period, date and quantity, oldest period first
	 */
	private static function corrections(array $movements): array {
		$lines = array_map(static fn (array $movement): array => [$movement['period'], $movement['date'], $movement['quantity']],
			array_values(array_filter($movements, static fn (array $movement): bool => $movement['kind'] === 'correction')));
		sort($lines);
		return $lines;
	}

	/**
	 * @param list<array<string, mixed>> $recount
	 * @return list<array{int, string, int|float}> the Recount's lines of the Legal leave types with a Balance
	 */
	private static function legalLines(array $recount): array {
		return array_values(array_map(static fn (array $line): array => [$line['year'], $line['leaveType'], $line['days']],
			array_filter($recount, static fn (array $line): bool => in_array($line['leaveType'], ['annualLeave', 'administrativeDay', 'training'], true))));
	}
}
