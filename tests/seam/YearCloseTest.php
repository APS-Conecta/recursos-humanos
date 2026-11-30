<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * The Year close and the lapse warnings (recursos-humanos#16, stories 5, 71, 77), through occ for
 * explicit days: the lapse warnings of 2 November of this year, then the close that runs on
 * 1 January of next year and closes this year.
 *
 * A Closed year is the instance's, not a class's: this class runs last (phpunit.seam.xml), and
 * the close runs once, after setUpBeforeClass has built every person each test reads. Each test
 * then reads what the close wrote, or acts on the Closed year. The days are those other classes
 * use too: March and February, which hold no Public holiday, and the first week of August, whose
 * only one is 15 August.
 */
class YearCloseTest extends SeamTestCase {
	use Workbooks;

	private const API = '/apps/recursos_humanos/api/v1';
	private const HR = 'role-recursos-humanos';

	private static string $officer;
	private static string $director;
	private static int $year;
	private static int $next;
	/** No Accumulation: their days lapse. */
	private static string $lapsing;
	/** A Registered Accumulation of this year. */
	private static string $accumulating;
	/** A Registered Accumulation of this year, whose carried days a Request of next year takes. */
	private static string $carrying;
	/** A Registered Accumulation of this year, whose carried days a Request of next year takes, and a holiday gives back. */
	private static string $returning;
	/** Last year's Annual leave from the Initial load, and a Registered Accumulation of this year. */
	private static string $loaded;
	private static string $loadedRut;
	/** On honorarios: no Balance, so no day lapses. */
	private static string $honorarios;
	/** Days of two Local leave types used: one lapses, one does not. */
	private static string $local;
	private static string $lapsingType;
	private static string $keptType;
	/** A Registered Annual leave in the first week of August of this year. */
	private static string $holiday;
	private static int $holidayRequest;
	/** An approved Annual leave of this year that HR registers after the close. */
	private static string $late;
	private static int $lateRequest;
	/** @var array{status: int, data: mixed} the loaded person's Accumulation preview, asked before the close */
	private static array $threePeriodsPreview;
	/** @var array{status: int, data: mixed} the loaded person's Accumulation, sent before the close */
	private static array $threePeriodsSent;
	/** @var array{status: int, data: mixed} the accumulating person's Accumulation preview, asked before the close */
	private static array $twoPeriodsPreview;
	/** What the close of last year printed, run after the Initial load. */
	private static string $lastYearClose;
	/** @var list<array{int, float|int}> the loaded person's Annual leave periods after the close of last year and the background job */
	private static array $loadedAfterLastYearClose;
	private static string $closed;
	/** Four years of service, completed before the closes: its start date is corrected after them. */
	private static string $recounted;
	private static string $recountedRut;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
		self::$director = self::person();
		self::joins(self::$director, 'role-director-cesfam');
		self::$year = self::thisYear();
		self::$next = self::$year + 1;

		self::$lapsing = self::staff(self::$officer);
		self::$accumulating = self::staff(self::$officer);
		self::$twoPeriodsPreview = self::ocs(self::$accumulating, 'GET', self::API . '/requests/accumulation/preview');
		self::accumulates(self::$accumulating);
		self::$carrying = self::staff(self::$officer);
		self::accumulates(self::$carrying);
		self::$returning = self::staff(self::$officer);
		self::accumulates(self::$returning);

		self::$loaded = self::person();
		self::$loadedRut = self::rut();
		$path = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		// Four years of service: 15 días hábiles of Annual leave last year and this year (Ley 19.378 art. 18).
		self::fill($path, [self::fourYearsRow(self::$loaded, self::$loadedRut, self::$year)]);
		$saved = self::upload(self::$officer, self::LOAD, $path);
		self::assertSame([201, 1], [$saved['status'], $saved['data']['saved']], json_encode($saved['data']));
		self::$lastYearClose = self::occ('recursos_humanos:year-close', '--date=' . self::$year . '-01-01');
		self::occ('background-job:execute', '--force-execute', self::job('OCA\\RecursosHumanos\\BackgroundJob\\YearClose'));
		self::$loadedAfterLastYearClose = self::periods(self::$officer, 'annualLeave', self::$loadedRut);
		self::$threePeriodsPreview = self::ocs(self::$loaded, 'GET', self::API . '/requests/accumulation/preview');
		self::$threePeriodsSent = self::accumulates(self::$loaded);

		self::$honorarios = self::person();
		self::completes(self::$officer, self::$honorarios, ['regime' => 'honorarios']);

		self::$local = self::staff(self::$officer);
		self::$lapsingType = self::adds(self::$officer, ['name' => 'Día de cumpleaños ' . bin2hex(random_bytes(2)), 'perYear' => 3, 'lapses' => true])['data']['localLeaveType']['id'];
		self::$keptType = self::adds(self::$officer, ['name' => 'Día de la salud ' . bin2hex(random_bytes(2)), 'perYear' => 3, 'lapses' => false])['data']['localLeaveType']['id'];
		self::approvedAndRegistered(self::$officer, self::$director, self::$local, self::$lapsingType, self::march(2, 0), self::march(2, 0));
		self::approvedAndRegistered(self::$officer, self::$director, self::$local, self::$keptType, self::march(2, 1), self::march(2, 1));

		self::$holiday = self::staff(self::$officer);
		self::$holidayRequest = self::approvedAndRegistered(self::$officer, self::$director, self::$holiday, 'annualLeave', self::weekdayOf('august', 1, 0), self::weekdayOf('august', 1, 4));
		self::$late = self::staff(self::$officer);
		self::$lateRequest = self::approved(self::$director, self::$late, 'annualLeave', self::march(1, 0), self::march(1, 4));

		self::$recounted = self::person();
		self::$recountedRut = self::completes(self::$officer, self::$recounted,
			['startDate' => (self::$year - 4) . '-03-04', 'regimeFrom' => (self::$year - 4) . '-03-04', 'priorMonths' => 0]);

		self::occ('recursos_humanos:lapse-warnings', '--date=' . self::$year . '-11-02');
		self::$closed = self::occ('recursos_humanos:year-close', '--date=' . self::$next . '-01-01');
	}

	public function testRunningTheCloseTwiceWritesTheMovementsOnce(): void {
		self::assertMatchesRegularExpression(sprintf('/^%d closed: \d+ Movements written\.$/', self::$year), trim(self::$closed));

		$again = self::occ('recursos_humanos:year-close', '--date=' . self::$next . '-01-01');

		self::assertSame(sprintf('%d is already closed, or no Movement is dated in it: nothing written.', self::$year), trim($again));
		$year = self::$year;
		self::assertSame([
			'annualLeave' => [[$year, "$year-12-31", -15, "Cierre de $year: vencen 15 días hábiles de Feriado legal $year sin usar."]],
			'administrativeDay' => [[$year, "$year-12-31", -6, "Cierre de $year: vencen 6 días hábiles de Días administrativos $year sin usar."]],
			'training' => [[$year, "$year-12-31", -5, "Cierre de $year: vencen 5 días hábiles de Capacitación $year sin usar."]],
		], array_map(static fn (string $type): array => self::closeLines(self::$lapsing, $type), ['annualLeave' => 'annualLeave', 'administrativeDay' => 'administrativeDay', 'training' => 'training']),
			'«Mis días» lists each Year close line once, with its date and quantity');
	}

	public function testAccumulatedAnnualLeaveCarriesIntoTheNewYearAndWithoutItLapses(): void {
		$year = self::$year;
		$next = self::$next;

		self::assertSame([[$year, "$year-12-31", -15, "Cierre de $year: 15 días hábiles de Feriado legal $year pasan a $next."],
			[$year, "$next-01-01", 15, "Desde el cierre de $year: 15 días hábiles de Feriado legal $year."]], self::closeLines(self::$accumulating, 'annualLeave'));
		self::assertSame([[$year, 15], [$next, 15]], self::periods(self::$accumulating, 'annualLeave'), 'the carried days keep their own period, beside next year\'s grant');
		self::assertSame([[$year, 0], [$next, 15]], self::periods(self::$lapsing, 'annualLeave'), 'without an Accumulation nothing of this year stays');
		self::assertSame([['year' => $next, 'balance' => 30, 'inFlight' => 0, 'available' => 30]], self::nextYearAvailable(self::$accumulating),
			'next year\'s Available adds the carried days');
		self::assertSame([['year' => $next, 'balance' => 15, 'inFlight' => 0, 'available' => 15]], self::nextYearAvailable(self::$lapsing));
	}

	public function testAnnualLeaveUsesTheAccumulatedPeriodFirst(): void {
		$from = self::weekdayOf('february', 1, 0, self::$next);
		$to = self::weekdayOf('february', 4, 4, self::$next);

		self::assertSame([['year' => self::$next, 'balance' => 30, 'inFlight' => 0, 'available' => 30]], self::nextYearAvailable(self::$carrying));

		$id = self::approvedAndRegistered(self::$officer, self::$director, self::$carrying, 'annualLeave', $from, $to);

		self::assertEqualsCanonicalizing([[self::$year, $from, -15], [self::$next, $from, -5]], self::ofKind(self::$carrying, 'use'), '20 days: the 15 carried first, then 5 of next year\'s');
		self::assertSame([[self::$year, 0], [self::$next, 10]], self::periods(self::$carrying, 'annualLeave'));
		self::assertSame(201, self::ocs(self::$carrying, 'POST', self::API . "/requests/$id/cancellation")['status']);
		self::assertSame(201, self::ocs(self::$director, 'POST', self::API . "/requests/$id/cancellation/confirmation")['status']);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/cancellation/registration")['status']);
		self::assertSame([[self::$year, 15], [self::$next, 15]], self::periods(self::$carrying, 'annualLeave'), 'a Cancellation gives each period its days back');
	}

	public function testAThirdPeriodLapses(): void {
		$year = self::$year;
		$last = $year - 1;

		self::assertEqualsCanonicalizing([[$last, "$year-12-31", -6.5], [$year, "$year-12-31", -15], [$year, ($year + 1) . '-01-01', 15]],
			self::quantities(self::closeLines(self::$loaded, 'annualLeave')), 'last year\'s loaded period lapses; this year\'s, accumulated, carries over');
		self::assertSame([[$last, 0], [$year, 15], [$year + 1, 15]], self::periods(self::$loaded, 'annualLeave'));
	}

	public function testTheCloseSkipsAYearWithNoMovementDatedInIt(): void {
		self::assertSame(sprintf('%d is already closed, or no Movement is dated in it: nothing written.', self::$year - 1), trim(self::$lastYearClose));
		self::assertSame([[self::$year - 1, 6.5], [self::$year, 15]], self::$loadedAfterLastYearClose,
			'neither the close of last year nor the background job lapses the previous period the Initial load set');
	}

	public function testAnAccumulationThatWouldKeepThreePeriodsWarnsThatTheOldestLapses(): void {
		$warning = sprintf('Tu feriado legal %d vence el 31 de diciembre de %d: no se guardan más de 2 períodos.', self::$year - 1, self::$year);

		self::assertSame([200, [$warning]], [self::$threePeriodsPreview['status'], self::$threePeriodsPreview['data']['warnings']]);
		self::assertSame([201, [$warning]], [self::$threePeriodsSent['status'], self::$threePeriodsSent['data']['request']['warnings']], 'it is sent all the same');
		self::assertSame([], self::$twoPeriodsPreview['data']['warnings'], 'with no earlier period open, nothing lapses');
	}

	public function testWarningsReachOnlyPeopleWithDaysThatWouldLapse(): void {
		$day = self::$year . '-11-02';

		$again = self::occ('recursos_humanos:lapse-warnings', "--date=$day");

		self::assertSame("The warnings of $day already went out: nobody warned again.", trim($again));
		$warned = self::notifications(self::$lapsing, $day, 'lapse');
		self::assertCount(1, $warned);
		self::assertSame(sprintf('Tienes días que vencen el 31 de diciembre de %d', self::$year), $warned[0]['subject']);
		self::assertStringStartsWith(sprintf('15 días hábiles de feriado legal %1$d, 6 días hábiles de días administrativos %1$d, 5 días hábiles de capacitación %1$d', self::$year), $warned[0]['message']);
		self::assertStringEndsWith(sprintf('úsalos antes. Para guardar tu feriado legal %d, pide acumularlo.', self::$year), $warned[0]['message']);
		$accumulated = self::notifications(self::$accumulating, $day, 'lapse');
		self::assertCount(1, $accumulated, 'their Administrative days still lapse');
		self::assertStringNotContainsString('feriado legal', $accumulated[0]['message'], 'a Registered Accumulation keeps the Annual leave');
		self::assertSame([], self::notifications(self::$honorarios, $day, 'lapse'), 'on honorarios no day lapses');
		$held = self::notifications(self::$late, $day, 'lapse');
		self::assertStringStartsWith(sprintf('10 días hábiles de feriado legal %1$d, 6 días hábiles de días administrativos %1$d, 5 días hábiles de capacitación %1$d', self::$year),
			$held[0]['message'], 'the days an approved Request holds do not lapse');
	}

	public function testAClosedYearAcceptsNoNewMovements(): void {
		$year = self::$year;
		$joiner = self::staff(self::$officer);

		$grants = self::occ('recursos_humanos:grants', "--date=$year-12-31");
		$registered = self::ocs(self::$officer, 'POST', self::API . '/requests/' . self::$lateRequest . '/registration');

		self::assertSame("0 grants written, due by $year-12-31.", trim($grants));
		self::assertSame([], array_values(array_filter(self::ocs($joiner, 'GET', self::API . '/me')['data']['person']['movements'],
			static fn (array $movement): bool => str_starts_with($movement['date'], "$year-"))), 'a record completed after the close gets no grant in the Closed year');
		self::assertSame(201, $registered['status'], json_encode($registered['data']));
		self::assertSame([[$year, self::$next . '-01-01', -5]], self::ofKind(self::$late, 'use'), 'the use is one Movement in the year after the Closed year, in the period the close kept');
		self::assertSame([[$year, 0], [self::$next, 15]], self::periods(self::$late, 'annualLeave'), 'the registration takes the held days, not next year\'s grant');
		self::assertStringStartsWith(sprintf('Corrección de %d: Folio %d: Feriado legal, ', $year, $registered['data']['request']['folio']),
			self::movements(self::$late, 'kind', 'use')[0]['reason']);
	}

	public function testARecountDifferenceInAClosedYearIsOneMovementInTheNextYear(): void {
		$start = (self::$year - 19) . '-03-04';
		$reason = 'Certificado de relación de servicios.';

		$preview = self::ocs(self::$officer, 'GET', self::API . '/people/' . self::$recountedRut . "/start-date/recount?startDate=$start");
		$answer = self::ocs(self::$officer, 'POST', self::API . '/people/' . self::$recountedRut . '/start-date', ['startDate' => $start, 'reason' => $reason]);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([[self::$year, 'annualLeave', 5, true], [self::$next, 'annualLeave', 5, false]],
			array_map(static fn (array $line): array => [$line['year'], $line['leaveType'], $line['days'], $line['closed']], $preview['data']['recount']));
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		$lines = array_map(static fn (array $movement): array => [$movement['period'], $movement['date'], $movement['quantity'], $movement['reason']],
			self::movements(self::$recounted, 'kind', 'correction'));
		sort($lines);
		$recount = 'Recálculo por la fecha de ingreso corregida: ' . $reason;
		self::assertSame([
			[self::$next, self::$next . '-01-01', 5, sprintf('Corrección de %d: %s', self::$year, $recount)],
			[self::$next, self::$next . '-01-01', 5, $recount],
		], $lines, 'the Closed year\'s difference is one Movement in the next year, none in it');
	}

	public function testAHolidayAddedInAClosedYearIsOneMovementInTheNextYear(): void {
		$day = self::weekdayOf('august', 1, 1);

		$added = self::ocs(self::$officer, 'POST', self::API . '/holidays', ['date' => $day, 'name' => 'Aniversario comunal ' . bin2hex(random_bytes(2)), 'scope' => 'local']);

		self::assertSame(201, $added['status'], json_encode($added['data']));
		$returns = self::movements(self::$holiday, 'kind', 'holidayReturn');
		self::assertSame([[self::$next, self::$next . '-01-01', 1]], self::ofKind(self::$holiday, 'holidayReturn'), 'one Movement in the year after the Closed year, none in it');
		self::assertStringStartsWith(sprintf('Corrección de %d: Devolución por nuevo día feriado: folio ', self::$year), $returns[0]['reason']);
		self::assertSame(self::$holidayRequest, $returns[0]['request']);
		self::assertSame(200, self::ocs(self::$officer, 'POST', self::API . "/holidays/{$added['data']['holiday']['id']}/removal")['status']);
	}

	public function testAHolidayReturnGoesToThePeriodItsUseCameFrom(): void {
		$from = self::weekdayOf('february', 1, 0, self::$next);
		self::approvedAndRegistered(self::$officer, self::$director, self::$returning, 'annualLeave', $from, self::weekdayOf('february', 1, 4, self::$next));

		$added = self::ocs(self::$officer, 'POST', self::API . '/holidays', ['date' => self::weekdayOf('february', 1, 2, self::$next), 'name' => 'Aniversario comunal ' . bin2hex(random_bytes(2)), 'scope' => 'local']);

		self::assertSame(201, $added['status'], json_encode($added['data']));
		self::assertSame([[self::$year, $from, 1]], self::ofKind(self::$returning, 'holidayReturn'), 'the 5 days came out of the carried period, so the day goes back to it');
		self::assertSame([[self::$year, 11], [self::$next, 15]], self::periods(self::$returning, 'annualLeave'));
		self::assertSame(200, self::ocs(self::$officer, 'POST', self::API . "/holidays/{$added['data']['holiday']['id']}/removal")['status']);
	}

	public function testYearCloseLapsesALocalTypeThatLapsesAndCarriesOverOneThatDoesNot(): void {
		$year = self::$year;
		$next = self::$next;

		self::assertSame([[$year, "$year-12-31", -2]], self::quantities(self::closeLines(self::$local, self::$lapsingType)));
		self::assertSame([[$year, "$year-12-31", -2], [$year, "$next-01-01", 2]], self::quantities(self::closeLines(self::$local, self::$keptType)));
		self::assertSame([[$year, 0], [$next, 3]], self::periods(self::$local, self::$lapsingType));
		self::assertSame([[$year, 2], [$next, 3]], self::periods(self::$local, self::$keptType), 'next year shows the carried days apart');
	}

	public function testTheCloseAndTheWarningsRefuseADateThatIsNoDay(): void {
		foreach (['recursos_humanos:year-close', 'recursos_humanos:lapse-warnings'] as $command) {
			[$code, $out] = self::occExit($command, '--date=' . self::$next . '-02-30');

			self::assertSame([2, 'The date is a YYYY-MM-DD day.'], [$code, trim($out)], $command);
		}
	}


	/**
	 * The person asks to accumulate this year's Annual leave, the Director approves it and HR
	 * registers it.
	 *
	 * @return array{status: int, data: mixed} the send
	 */
	private static function accumulates(string $person): array {
		$sent = self::ocs($person, 'POST', self::API . '/requests/accumulation', ['comment' => '']);
		self::assertSame(201, $sent['status'], json_encode($sent['data']));
		$id = $sent['data']['request']['id'];
		self::assertSame(201, self::ocs(self::$director, 'POST', self::API . "/requests/$id/approval")['status']);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status']);
		return $sent;
	}

	/** @return list<array{int, string, float|int, string}> the person's Year close lines of a Leave type, as «Mis días» lists them, oldest first: period, date, quantity and reason */
	private static function closeLines(string $person, string $type): array {
		$lines = array_map(static fn (array $movement): array => [$movement['period'], $movement['date'], $movement['quantity'], $movement['reason']],
			array_values(array_filter(self::movements($person, 'kind', 'yearClose'), static fn (array $movement): bool => $movement['leaveType'] === $type)));
		return array_reverse($lines);
	}

	/** @return list<array{int, string, float|int}> the person's Movements of a kind, newest first: period, date and quantity */
	private static function ofKind(string $person, string $kind): array {
		return array_map(static fn (array $movement): array => [$movement['period'], $movement['date'], $movement['quantity']], self::movements($person, 'kind', $kind));
	}

	/**
	 * @param list<array{int, string, float|int, string}> $lines
	 * @return list<array{int, string, float|int}> the lines without their reasons
	 */
	private static function quantities(array $lines): array {
		return array_map(static fn (array $line): array => array_slice($line, 0, 3), $lines);
	}

	/** @return list<array<string, mixed>> Available for 5 días hábiles of Annual leave in March of next year, as «Nueva solicitud» counts it */
	private static function nextYearAvailable(string $person): array {
		return self::previews($person, ['leaveType' => 'annualLeave', 'from' => self::march(1, 0, self::$next), 'to' => self::march(1, 4, self::$next)])['data']['available'];
	}
}
