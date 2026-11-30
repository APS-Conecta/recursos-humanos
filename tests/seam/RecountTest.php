<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * Corrections and the Recount (recursos-humanos#18; ADR 0001): HR corrects a Balance with a
 * reason as a new Movement, and corrects a start date or a Regime through a Recount that previews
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
	private static string $previewedRut;
	/** Loaded like $previewed: its start date is corrected. */
	private static string $corrected;
	private static string $correctedRut;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
		self::$year = self::thisYear();
		self::$previewed = self::person();
		self::$previewedRut = self::rut();
		self::$corrected = self::person();
		self::$correctedRut = self::rut();
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::fill($path, [self::fourYearsRow(self::$previewed, self::$previewedRut, self::$year), self::fourYearsRow(self::$corrected, self::$correctedRut, self::$year)]);
		$saved = self::upload(self::$officer, self::LOAD, $path);
		self::assertSame([201, 2], [$saved['status'], $saved['data']['saved']], json_encode($saved['data']));
	}

	public function testAStartDateFifteenYearsEarlierPreviewsEachYearsDifferenceAndWritesNothing(): void {
		$before = self::ocs(self::$officer, 'GET', self::APP . '/people/' . self::$previewedRut)['data']['person'];

		$preview = self::ocs(self::$officer, 'GET', self::APP . '/people/' . self::$previewedRut . '/start-date/recount?startDate=' . self::fifteenYearsEarlier());

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		// Two years of service last year and three this year are 15 días hábiles; seventeen and eighteen are 20 (Ley 19.378 art. 18).
		self::assertSame([
			['year' => self::$year - 1, 'leaveType' => 'annualLeave', 'leaveTypeTitle' => 'Feriado legal', 'measure' => 'days', 'days' => 5, 'closed' => false],
			['year' => self::$year, 'leaveType' => 'annualLeave', 'leaveTypeTitle' => 'Feriado legal', 'measure' => 'days', 'days' => 5, 'closed' => false],
		], $preview['data']['recount']);
		$after = self::ocs(self::$officer, 'GET', self::APP . '/people/' . self::$previewedRut)['data']['person'];
		self::assertSame([$before['startDate'], $before['movements'], $before['trail']], [$after['startDate'], $after['movements'], $after['trail']], 'a preview writes nothing');
	}

	public function testConfirmingAStartDateWritesEachYearsDifferenceWithTheReasonAndNotifiesNobody(): void {
		$start = self::fifteenYearsEarlier();

		$answer = self::ocs(self::$officer, 'POST', self::APP . '/people/' . self::$correctedRut . '/start-date', ['startDate' => $start, 'reason' => self::REASON]);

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

	public function testARegimeChangeBackToJanuaryPreviewsItsRecountAndTheChangeTakesTheGrantsBack(): void {
		[$staff, $rut] = self::staffAndRut();
		$change = ['regime' => 'honorarios', 'from' => self::$year . '-01-01'];

		$preview = self::ocs(self::$officer, 'GET', self::APP . "/people/$rut/regimes/recount?" . http_build_query($change));
		$movementsBefore = self::ocs(self::$officer, 'GET', self::APP . "/people/$rut")['data']['person']['movements'];
		$answer = self::ocs(self::$officer, 'POST', self::APP . "/people/$rut/regimes", $change + ['reason' => 'Contrato a honorarios desde enero, no en planta.']);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([[self::$year, 'annualLeave', -15], [self::$year, 'administrativeDay', -6], [self::$year, 'training', -5]],
			self::legalLines($preview['data']['recount']));
		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		self::assertCount(count($movementsBefore) + count($preview['data']['recount']), $answer['data']['person']['movements'], 'the change writes what its preview showed');
		self::assertSame([0, 0, 0], self::legal(array_column($answer['data']['person']['days']['balances'], 'balance')));
		self::assertSame([], self::appNotifications($staff));
	}

	public function testARegimeChangeDatedLastYearPreviewsLastYearsDifferenceToo(): void {
		$preview = self::ocs(self::$officer, 'GET', self::APP . '/people/' . self::$previewedRut . '/regimes/recount?'
			. http_build_query(['regime' => 'honorarios', 'from' => (self::$year - 1) . '-01-01']));

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		$last = self::$year - 1;
		self::assertSame([[$last, 'annualLeave', -15], [$last, 'administrativeDay', -6], [$last, 'training', -5],
			[self::$year, 'annualLeave', -15], [self::$year, 'administrativeDay', -6], [self::$year, 'training', -5]], self::legalLines($preview['data']['recount']));
	}

	public function testABalanceCorrectionIsAMovementWithItsReasonInThePersonsTrail(): void {
		[$staff, $rut] = self::staffAndRut();

		$answer = self::ocs(self::$officer, 'POST', self::APP . "/people/$rut/corrections",
			['leaveType' => 'administrativeDay', 'period' => self::$year, 'days' => -1.5, 'reason' => 'Día y medio tomado antes de la app, folio en papel 112.']);

		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		$corrections = array_values(array_filter(self::ocs($staff, 'GET', self::APP . '/me')['data']['person']['movements'],
			static fn (array $movement): bool => $movement['kind'] === 'correction'));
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
		[$staff, $rut] = self::staffAndRut();
		$before = self::ocs(self::$officer, 'GET', self::APP . "/people/$rut")['data']['person']['movements'];

		$answer = self::ocs(self::$officer, 'POST', self::APP . "/people/$rut/corrections",
			array_replace(['leaveType' => 'annualLeave', 'period' => self::$year, 'days' => 1, 'reason' => 'Corrección.'], $change));

		self::assertSame([$status, $message], [$answer['status'], $answer['data']['message'] ?? null]);
		self::assertSame($before, self::ocs(self::$officer, 'GET', self::APP . "/people/$rut")['data']['person']['movements']);
	}

	public function testAnHourBalanceIsCorrectedInHoursUpToAYearsHours(): void {
		[$staff, $rut] = self::staffAndRut();
		$type = self::adds(self::$officer, ['name' => 'Horas de compensación ' . bin2hex(random_bytes(2)), 'measure' => 'hours', 'perYear' => 16])['data']['localLeaveType']['id'];
		$path = self::APP . "/people/$rut/corrections";

		$above = self::ocs(self::$officer, 'POST', $path, ['leaveType' => $type, 'period' => self::$year, 'days' => 8784.5, 'reason' => 'Corrección.']);
		$corrected = self::ocs(self::$officer, 'POST', $path, ['leaveType' => $type, 'period' => self::$year, 'days' => 2.5, 'reason' => 'Horas trabajadas en campaña de vacunación.']);

		self::assertSame([422, 'Las horas van de -8784 a 8784, sin 0, en horas enteras o medias horas.'], [$above['status'], $above['data']['message']]);
		self::assertSame(201, $corrected['status'], json_encode($corrected['data']));
		self::assertSame(18.5, self::balance($staff, $type)['balance']);
	}

	public function testAStartDateCorrectionIsRefusedWithTheReason(): void {
		[$staff, $rut] = self::staffAndRut();
		$path = self::APP . "/people/$rut/start-date";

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
		self::assertSame('2019-03-04', self::ocs(self::$officer, 'GET', self::APP . "/people/$rut")['data']['person']['startDate']);
	}

	public function testARegimeChangeAndItsPreviewAreRefusedWithTheReason(): void {
		[, $rut] = self::staffAndRut();
		$preview = static fn (string $regime, string $from): array => self::ocs(self::$officer, 'GET', self::APP . "/people/$rut/regimes/recount?" . http_build_query(['regime' => $regime, 'from' => $from]));

		$answers = [
			'a reason too long' => self::ocs(self::$officer, 'POST', self::APP . "/people/$rut/regimes", ['regime' => 'honorarios', 'from' => self::$year . '-01-01', 'reason' => str_repeat('a', 1001)]),
			'a preview of no Regime' => $preview('contrata', self::$year . '-01-01'),
			'a preview of no day' => $preview('honorarios', self::$year . '-02-30'),
			'a preview of the same Regime' => $preview('estatutoAps', self::$year . '-01-01'),
			'a preview on a line\'s date' => $preview('honorarios', '2019-03-04'),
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
		self::assertCount(1, self::ocs(self::$officer, 'GET', self::APP . "/people/$rut")['data']['person']['regimes']);
	}

	public function testOnlyHrCorrectsAndPreviewsAndNobodyReachesAnUnknownRut(): void {
		[$staff, $rut] = self::staffAndRut();
		$unknown = self::rut();
		$calls = static fn (string $rut): array => [
			['GET', self::APP . "/people/$rut/start-date/recount?startDate=2018-03-04", null],
			['POST', self::APP . "/people/$rut/start-date", ['startDate' => '2018-03-04', 'reason' => 'Corrección.']],
			['GET', self::APP . "/people/$rut/regimes/recount?regime=honorarios&from=" . self::$year . '-01-01', null],
			['POST', self::APP . "/people/$rut/corrections", ['leaveType' => 'annualLeave', 'period' => self::$year, 'days' => 1, 'reason' => 'Corrección.']],
		];

		foreach ($calls($rut) as [$method, $path, $body]) {
			$answer = self::ocs($staff, $method, $path, $body);
			self::assertSame([403, 'Solo Recursos Humanos completa y cambia las fichas del personal.'], [$answer['status'], $answer['data']['message']], "$method $path");
		}
		foreach ($calls($unknown) as [$method, $path, $body]) {
			$answer = self::ocs(self::$officer, $method, $path, $body);
			self::assertSame([404, 'No encontramos a esa persona.'], [$answer['status'], $answer['data']['message']], "$method $path");
		}
		self::assertSame('2019-03-04', self::ocs(self::$officer, 'GET', self::APP . "/people/$rut")['data']['person']['startDate']);
	}

	/** @return array{string, string} a fresh account under the Estatuto APS since 2019, completed by HR, and its RUT */
	private static function staffAndRut(): array {
		$staff = self::staff(self::$officer);
		return [$staff, self::entry(self::$officer, $staff)['rut']];
	}

	/** Fifteen years before the four years of service the loaded people have. */
	private static function fifteenYearsEarlier(): string {
		return (self::$year - 19) . '-03-04';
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
