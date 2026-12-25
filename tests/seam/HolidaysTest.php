<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use RuntimeException;

/**
 * Public holidays (recursos-humanos#17, stories 18, 63, 64, 78): HR adds and removes the regional
 * and local days, the holiday refresh adds the online list's late additions, and each change
 * recounts the Requests that cover the day at once: a Registered one gets the day back by a
 * Movement, a half day its half (recursos-humanos#9), and the person and HR hear of it.
 *
 * The online list is a stub the test serves inside the instance (PHP's built-in server), so the
 * suite never reaches the network. The dates are October's of this year, which no other class
 * counts in, one week per test that adds a holiday (the worker's, two, and in December the next
 * year's); each day is one the year's list does not have yet. A Request of an earlier run may cover
 * it too, so a count of Requests recounted is at least this test's.
 */
class HolidaysTest extends SeamTestCase {
	private const HR = 'role-recursos-humanos';
	private const JOB = 'OCA\\RecursosHumanos\\BackgroundJob\\HolidayRefresh';
	private const REFRESH_DEADLINE = 30;

	private static string $officer;
	private static string $director;
	private static int $year;
	/** @var resource the stub online list's server */
	private static $stub;
	private static string $stubDir;
	private static int $stubPort;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
		self::$director = self::person();
		self::joins(self::$director, 'role-director-cesfam');
		self::$year = self::thisYear();

		self::$stubDir = sys_get_temp_dir() . '/rh-holidays-' . bin2hex(random_bytes(4));
		mkdir(self::$stubDir . '/list', 0700, true);
		self::$stubPort = self::freePort();
		$stub = proc_open(['php', '-S', '127.0.0.1:' . self::$stubPort, '-t', self::$stubDir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
		if ($stub === false) {
			throw new RuntimeException('the stub online list did not start');
		}
		self::$stub = $stub;
		for ($try = 0; @fsockopen('127.0.0.1', self::$stubPort) === false; $try++) {
			if ($try > 50) {
				throw new RuntimeException('the stub online list does not answer');
			}
			usleep(100_000);
		}
		// The stub listens on the instance itself, which Nextcloud's HTTP client refuses by default.
		self::occ('config:system:set', 'allow_local_remote_servers', '--value=true', '--type=boolean');
		self::source('/list/%d.json');
	}

	public static function tearDownAfterClass(): void {
		self::occ('config:app:delete', 'recursos_humanos', 'holiday_source');
		self::occ('config:system:delete', 'allow_local_remote_servers');
		proc_terminate(self::$stub);
		proc_close(self::$stub);
		array_map('unlink', glob(self::$stubDir . '/list/*') ?: []);
		rmdir(self::$stubDir . '/list');
		rmdir(self::$stubDir);
		parent::tearDownAfterClass();
	}

	public function testALocalHolidayInsideARegisteredRequestReturnsOneDayByMovementAndNotifiesThePersonAndHr(): void {
		[$from, $to] = self::week(1);
		[$person, $id] = self::registered($from, $to);
		$asked = self::request($person, $id);
		$before = self::balance($person, 'annualLeave')['balance'];
		$day = self::freeDay(self::$officer, $from, $to);
		$name = 'Aniversario comunal ' . bin2hex(random_bytes(2));

		$added = self::ocs(self::$officer, 'POST', self::HOLIDAYS, ['date' => $day, 'name' => $name, 'scope' => 'local']);

		self::assertSame(201, $added['status'], json_encode($added['data']));
		self::assertSame(['date' => $day, 'name' => $name, 'scope' => 'local', 'source' => 'hr'], array_diff_key($added['data']['holiday'], ['id' => 0]));
		self::assertIsInt($added['data']['holiday']['id']);
		self::assertGreaterThanOrEqual(1, $added['data']['recounted'], 'this Request at least');
		$recounted = self::request($person, $id);
		self::assertSame($asked['days'] - 1, $recounted['days'], 'the day no longer counts');
		self::assertEquals($recounted['days'], array_sum(array_column($recounted['years'], 'days')), 'its days are the sum of its years');
		self::assertContains(['date' => $day, 'reason' => 'holiday', 'name' => $name, 'scope' => 'local', 'source' => 'hr'], $recounted['skipped']);
		self::assertSame($before + 1, self::balance($person, 'annualLeave')['balance'], 'the day is back in the Balance');
		$returns = self::movements($person, 'kind', 'holidayReturn');
		self::assertCount(1, $returns);
		self::assertSame([1, $id, self::$year, self::$officer], [$returns[0]['quantity'], $returns[0]['request'], $returns[0]['period'], $returns[0]['actor']['uid']]);
		self::assertStringStartsWith(sprintf('Devolución por nuevo día feriado: folio %d, Feriado legal, ', $recounted['folio']), $returns[0]['reason']);
		$told = self::notification($person, $id);
		self::assertSame('Se recalculó tu solicitud', $told['subject']);
		self::assertStringContainsString($name, $told['message']);
		self::assertSame("Se recalculó la solicitud de $person", self::notification(self::$officer, $id)['subject'], 'HR hears of it too');

		self::removes($added['data']['holiday']['id']);
	}

	public function testRemovingALocalHolidayCountsTheDayAgainAndTakesItBack(): void {
		[$from, $to] = self::week(2);
		[$person, $id] = self::registered($from, $to);
		$asked = self::request($person, $id);
		$before = self::balance($person, 'annualLeave')['balance'];
		$added = self::ocs(self::$officer, 'POST', self::HOLIDAYS, ['date' => self::freeDay(self::$officer, $from, $to), 'name' => 'Fiesta costumbrista', 'scope' => 'regional']);
		self::assertSame(201, $added['status'], json_encode($added['data']));

		$removed = self::ocs(self::$officer, 'POST', self::HOLIDAYS . "/{$added['data']['holiday']['id']}/removal");

		self::assertSame(200, $removed['status'], json_encode($removed['data']));
		self::assertGreaterThanOrEqual(1, $removed['data']['recounted'], 'this Request at least');
		self::assertSame($asked['days'], self::request($person, $id)['days']);
		self::assertSame($before, self::balance($person, 'annualLeave')['balance'], 'the day returned is taken again');
		self::assertSame([-1, 1], array_column(self::movements($person, 'kind', 'holidayReturn'), 'quantity'), 'newest first: taken back, then returned');
		self::assertStringStartsWith('Día feriado quitado: folio ', self::movements($person, 'kind', 'holidayReturn')[0]['reason']);
		self::assertNotContains($added['data']['holiday']['date'], array_column(self::holidays(self::$officer, self::$year)['holidays'], 'date'));
	}

	public function testARequestInFlightIsRecountedSoItsDaysStayTheSumOfItsYears(): void {
		[$from, $to] = self::week(3);
		$person = self::person();
		self::completes(self::$officer, $person);
		$asked = self::asks($person, 'annualLeave', $from, $to);
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$request = $asked['data']['request'];
		$available = self::balance($person, 'annualLeave')['available'];

		$added = self::ocs(self::$officer, 'POST', self::HOLIDAYS, ['date' => self::freeDay(self::$officer, $from, $to), 'name' => 'Feria regional', 'scope' => 'regional']);

		self::assertGreaterThanOrEqual(1, $added['data']['recounted'], json_encode($added['data']));
		$recounted = self::request($person, $request['id']);
		self::assertSame([$request['days'] - 1, 'pending'], [$recounted['days'], $recounted['state']]);
		self::assertEquals($recounted['days'], array_sum(array_column($recounted['years'], 'days')));
		self::assertSame($available + 1, self::balance($person, 'annualLeave')['available'], 'Available frees the day');
		self::assertSame([], self::movements($person, 'kind', 'holidayReturn'), 'nothing was taken yet, so nothing is returned');
		self::assertSame('Se recalculó tu solicitud', self::notification($person, $request['id'])['subject']);

		self::removes($added['data']['holiday']['id']);
	}

	public function testAHalfDayOnANewHolidayGetsItsHalfBackAndItsDaysStayTheSumOfItsYears(): void {
		$day = self::freeDay(self::$officer, ...self::week(8));
		$person = self::person();
		self::completes(self::$officer, $person);
		$asked = self::sends($person, ['leaveType' => 'administrativeDay', 'from' => $day, 'to' => $day, 'half' => 'morning']);
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$id = $asked['data']['request']['id'];
		self::assertSame(201, self::ocs(self::$director, 'POST', self::APP . "/requests/$id/approval")['status']);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::APP . "/requests/$id/registration")['status']);

		$added = self::ocs(self::$officer, 'POST', self::HOLIDAYS, ['date' => $day, 'name' => 'Aniversario comunal ' . bin2hex(random_bytes(2)), 'scope' => 'local']);

		self::assertSame(201, $added['status'], json_encode($added['data']));
		$recounted = self::request($person, $id);
		self::assertEquals(0, $recounted['days'], 'the half day no longer counts');
		self::assertEquals($recounted['days'], array_sum(array_column($recounted['years'], 'days')), 'its days are the sum of its years');
		self::assertSame([0.5], array_column(self::movements($person, 'kind', 'holidayReturn'), 'quantity'), 'the half day is back in the Balance');

		self::removes($added['data']['holiday']['id']);
	}

	public function testARefreshThatAddsAnElectionDayRecountsTheCoveredRequests(): void {
		[$from, $to] = self::week(4);
		[$person, $id] = self::registered($from, $to);
		$asked = self::request($person, $id);
		$election = self::freeDay(self::$officer, $from, $to);
		self::serves(['status' => 'success', 'data' => [
			['date' => self::$year . '-01-01', 'title' => 'Año Nuevo', 'type' => 'Civil', 'inalienable' => true, 'extra' => 'Civil e Irrenunciable'],
			['date' => $election, 'title' => 'Elecciones Presidenciales y Parlamentarias', 'type' => 'Civil', 'inalienable' => true, 'extra' => 'Civil e Irrenunciable'],
		]]);

		$output = self::occ('recursos_humanos:holidays', '--year=' . self::$year);

		self::assertStringContainsString(sprintf('1 Public holidays added to %d', self::$year), $output);
		$list = self::holidays(self::$officer, self::$year);
		self::assertSame(['date' => $election, 'name' => 'Elecciones Presidenciales y Parlamentarias', 'scope' => 'national', 'source' => 'online'],
			array_diff_key(array_column($list['holidays'], null, 'date')[$election], ['id' => 0]));
		self::assertSame(1, count(array_keys(array_column($list['holidays'], 'date'), self::$year . '-01-01')), 'a day the list has is not added twice');
		self::assertRefreshShows(['checkedOn' => self::today(), 'failedOn' => null]);
		self::assertSame($asked['days'] - 1, self::request($person, $id)['days']);
		self::assertSame([1], array_column(self::movements($person, 'kind', 'holidayReturn'), 'quantity'));
		self::assertNull(self::movements($person, 'kind', 'holidayReturn')[0]['actor'], 'the app wrote it on its own');
		self::assertSame('Se recalculó tu solicitud', self::notification($person, $id)['subject']);

		self::assertStringContainsString(sprintf('0 Public holidays added to %d', self::$year), self::occ('recursos_humanos:holidays', '--year=' . self::$year), 'a second run adds nothing');
	}

	public function testARefreshThatListsALocalDayMakesItNationalSoHrCannotRemoveIt(): void {
		[$from, $to] = self::week(6);
		[$person] = self::registered($from, $to);
		$day = self::freeDay(self::$officer, $from, $to);
		$added = self::ocs(self::$officer, 'POST', self::HOLIDAYS, ['date' => $day, 'name' => 'Elecciones Primarias', 'scope' => 'local']);
		self::assertSame(201, $added['status'], json_encode($added['data']));
		$id = $added['data']['holiday']['id'];
		$balance = self::balance($person, 'annualLeave')['balance'];
		self::serves(['status' => 'success', 'data' => [['date' => $day, 'title' => 'Elecciones Primarias', 'type' => 'Civil', 'inalienable' => true]]]);

		self::occ('recursos_humanos:holidays', '--year=' . self::$year);

		self::assertSame(['scope' => 'national', 'source' => 'online', 'id' => $id],
			array_intersect_key(array_column(self::holidays(self::$officer, self::$year)['holidays'], null, 'date')[$day], ['scope' => 0, 'source' => 0, 'id' => 0]));
		self::assertSame([422, ['message' => 'Solo se quitan los días feriados regionales y locales que agregó Recursos Humanos.']],
			self::answer(self::ocs(self::$officer, 'POST', self::HOLIDAYS . "/$id/removal")));
		self::assertSame($balance, self::balance($person, 'annualLeave')['balance'], 'the day stays returned: nothing recounts it');
	}

	public function testWithNoHrOfficerTheRefreshStillTellsThePersonTheBalanceShowsTheReturnedDay(): void {
		[$from, $to] = self::week(7);
		[$person, $id] = self::registered($from, $to);
		self::serves(['status' => 'success', 'data' => [['date' => self::freeDay(self::$officer, $from, $to), 'title' => 'Elecciones Regionales', 'type' => 'Civil', 'inalienable' => true]]]);
		$officers = json_decode(self::occ('group:list', '--output=json'), true, flags: JSON_THROW_ON_ERROR)[self::HR];
		foreach ($officers as $uid) {
			self::occ('group:removeuser', self::HR, $uid);
		}
		try {
			self::occ('recursos_humanos:holidays', '--year=' . self::$year);
		} finally {
			foreach ($officers as $uid) {
				self::joins($uid, self::HR);
			}
		}

		self::assertSame([1], array_column(self::movements($person, 'kind', 'holidayReturn'), 'quantity'));
		self::assertStringEndsWith(', y tu saldo ya lo refleja.', self::notification($person, $id)['message']);
	}

	public function testAFailedRefreshKeepsTheLastListAndShowsAWarning(): void {
		self::serves(['status' => 'success', 'data' => [['date' => self::$year . '-01-01', 'title' => 'Año Nuevo']]]);
		self::occ('recursos_humanos:holidays', '--year=' . self::$year);
		$last = self::holidays(self::$officer, self::$year)['holidays'];
		self::assertRefreshShows(['checkedOn' => self::today(), 'failedOn' => null]);
		$day = self::$year . '-10-01';
		$failures = [
			'an answer that is not 2xx' => ['/missing/%d.json', null],
			'a body that is not JSON' => ['/list/%d.json', '<html>'],
			'a status other than success' => ['/list/%d.json', ['status' => 'error', 'message' => 'Not found']],
			'no data' => ['/list/%d.json', ['status' => 'success', 'data' => []]],
			'a day of another year' => ['/list/%d.json', ['status' => 'success', 'data' => [['date' => (self::$year + 1) . '-10-01', 'title' => 'Otro año']]]],
			'a day that is not real' => ['/list/%d.json', ['status' => 'success', 'data' => [['date' => self::$year . '-02-30', 'title' => 'No existe']]]],
			'a holiday with no name' => ['/list/%d.json', ['status' => 'success', 'data' => [['date' => $day, 'title' => ' ']]]],
			'a name above 100 characters' => ['/list/%d.json', ['status' => 'success', 'data' => [['date' => $day, 'title' => str_repeat('a', 101)]]]],
			'a body above 256 KiB' => ['/list/%d.json', ['status' => 'success', 'data' => [['date' => $day, 'title' => 'Grande', 'extra' => str_repeat('a', 262_144)]]]],
			'a list nobody answers for' => [null, null],
		];

		foreach ($failures as $case => [$path, $body]) {
			self::source($path ?? '/list/%d.json', $path === null ? self::freePort() : self::$stubPort);
			if ($body !== null) {
				self::serves($body);
			}
			[$code, $output] = self::occExit('recursos_humanos:holidays', '--year=' . self::$year);

			self::assertNotSame(0, $code, "$case fails the refresh: $output");
			self::assertStringContainsString(sprintf('The online Public holiday list for %d could not be read', self::$year), $output, $case);
			self::assertSame($last, self::holidays(self::$officer, self::$year)['holidays'], "$case keeps the last list");
		}
		self::assertRefreshShows(['checkedOn' => self::today(), 'failedOn' => self::today()], '«Ajustes» shows the warning');

		self::source('/list/%d.json');
		self::serves(['status' => 'success', 'data' => [['date' => self::$year . '-01-01', 'title' => 'Año Nuevo']]]);
		self::occ('recursos_humanos:holidays', '--year=' . self::$year);
		self::assertRefreshShows(['checkedOn' => self::today(), 'failedOn' => null], 'a refresh that works clears the warning');
	}

	public function testTheBackgroundJobRefreshesOnItsFirstRun(): void {
		// The holiday refresh reads this year's online list, or the next year's in December: only that year's
		// list is valid, so a job that reads the other year fails.
		$due = self::refreshed();
		$other = $due === self::$year ? self::$year + 1 : self::$year;
		self::serves(['status' => 'success', 'data' => [['date' => $due . '-01-01', 'title' => 'Año Nuevo']]], $due);
		self::serves('not a list', $other);
		self::forgetsRefreshes();
		self::assertRefreshShows(['checkedOn' => null, 'failedOn' => null], 'no refresh has run');
		$job = self::job(self::JOB);

		self::occ('background-job:execute', '--force-execute', $job);

		self::assertRefreshShows(['checkedOn' => self::today(), 'failedOn' => null]);
	}

	public function testAWorkerThatCountedARequestBeforeHrAddedALocalHolidayGivesEachDayBackOnce(): void {
		$year = self::refreshed();
		$from = self::weekdayOf('october', 9, 0, $year);
		$to = self::weekdayOf('october', 10, 4, $year);
		$person = self::staff(self::$officer);
		$asked = self::asks($person, 'annualLeave', $from, $to);
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$request = $asked['data']['request'];

		$local = 0;
		self::withWorker([self::JOB, self::REWRITE], static function (string $output) use ($year, $from, $to, &$local): void {
			// The worker's holiday refresh adds the range's next free day from the online list.
			$refreshes = static function () use ($output, $year, $from, $to): void {
				self::serves(['status' => 'success', 'data' => [['date' => self::freeDay(self::$officer, $from, $to), 'title' => 'Elecciones', 'type' => 'Civil']]], $year);
				self::forgetsRefreshes();
				// The worker keeps the app config it read, but a rewrite reads it again: the refresh is due.
				self::rewrittenBy($output, static fn (): string => self::staff(self::$officer));
				$begun = self::begun($output, self::JOB);
				self::whileOff(static fn (): null => null);
				self::ended($output, self::JOB, $begun);
			};
			$refreshes();
			$added = self::ocs(self::$officer, 'POST', self::HOLIDAYS, ['date' => self::freeDay(self::$officer, $from, $to), 'name' => 'Aniversario comunal', 'scope' => 'local']);
			self::assertSame(201, $added['status'], json_encode($added['data']));
			$local = $added['data']['holiday']['id'];
			$refreshes();
		});

		$recounted = self::request($person, $request['id']);
		self::assertSame($request['days'] - 3, $recounted['days'], 'two days of the online list and one of HR');
		self::assertEquals($recounted['days'], array_sum(array_column($recounted['years'], 'days')), 'its days are the sum of its years');

		self::removes($local);
	}

	public function testAWebRequestReadsTheYearsPublicHolidaysAndTheRulesOnce(): void {
		$person = self::staff(self::$officer);
		foreach ([self::week(1), self::week(2)] as [$from, $to]) {
			self::assertSame(201, self::asks($person, 'annualLeave', $from, $to)['status']);
		}
		$log = sys_get_temp_dir() . '/rh-queries-' . bin2hex(random_bytes(4));
		$settings = ['query_log_file' => $log, 'query_log_file_requestid' => 'yes', 'query_log_file_parameters' => 'yes'];
		foreach ($settings as $key => $value) {
			self::occ('config:system:set', $key, "--value=$value");
		}
		$queries = [];
		try {
			// The web server reads config.php again after a few seconds.
			for ($deadline = microtime(true) + 30; $queries === [];) {
				self::assertLessThan($deadline, microtime(true), 'no query of the web request in the log');
				self::assertCount(2, self::ocs($person, 'GET', self::APP . '/requests')['data']['requests']);
				$lines = is_file($log) ? array_map(static fn (string $line): array => explode("\t", $line, 2), file($log, FILE_IGNORE_NEW_LINES) ?: []) : [];
				// The web request that read the person's Requests, by its id.
				$ids = array_column(array_filter($lines, static fn (array $line): bool => str_contains($line[1] ?? '', 'rh_requests') && str_contains($line[1], $person)), 0);
				$queries = array_column(array_filter($lines, static fn (array $line): bool => $line[0] === end($ids)), 1);
				usleep(500_000);
			}
		} finally {
			foreach (array_keys($settings) as $key) {
				self::occ('config:system:delete', $key);
			}
			@unlink($log);
		}

		foreach (['rh_holidays', 'rh_rule_versions'] as $table) {
			self::assertCount(1, preg_grep("/$table/", $queries) ?: [], "$table is read once");
		}
	}

	public function testTheYearListsEachHolidayWithItsScopeAndSource(): void {
		$list = self::holidays(self::$officer, self::$year);

		self::assertContains(['date' => self::$year . '-01-01', 'name' => 'Año Nuevo', 'scope' => 'national', 'source' => 'shipped', 'id' => null], $list['holidays']);
		self::assertSame(array_values(array_unique(array_column($list['holidays'], 'date'))), array_column($list['holidays'], 'date'), 'one entry per day, by date');
		self::assertSame(['checkedOn', 'failedOn'], array_keys($list['refresh']));
	}

	public function testOnlyHrChangesTheListAndEachRefusalSaysWhy(): void {
		$staff = self::person();
		$day = self::freeDay(self::$officer, ...self::week(5));
		$online = array_values(array_filter(self::holidays(self::$officer, self::$year)['holidays'], static fn (array $holiday): bool => $holiday['source'] === 'online'));
		$refusals = [
			'a national day' => [['date' => $day, 'name' => 'Feriado', 'scope' => 'national'], 'Elige si el día feriado es regional o local: los nacionales vienen con la aplicación.'],
			'another scope' => [['date' => $day, 'name' => 'Feriado', 'scope' => 'comunal'], 'Elige si el día feriado es regional o local: los nacionales vienen con la aplicación.'],
			'no day' => [['date' => '', 'name' => 'Feriado', 'scope' => 'local'], 'Elige el día feriado.'],
			'a day that is not real' => [['date' => self::$year . '-02-30', 'name' => 'Feriado', 'scope' => 'local'], 'Elige el día feriado.'],
			'another form of the day' => [['date' => '1/10/' . self::$year, 'name' => 'Feriado', 'scope' => 'local'], 'Elige el día feriado.'],
			'no name' => [['date' => $day, 'name' => '  ', 'scope' => 'local'], 'Escribe el nombre del día feriado.'],
			'a name above 100 characters' => [['date' => $day, 'name' => str_repeat('a', 101), 'scope' => 'local'], 'El nombre va en a lo más 100 caracteres.'],
			'a day that already is one' => [['date' => self::$year . '-01-01', 'name' => 'Otro', 'scope' => 'local'], sprintf('El 1 de enero de %d ya es día feriado: Año Nuevo.', self::$year)],
			'a year with no list' => [['date' => '2099-10-01', 'name' => 'Feriado', 'scope' => 'local'], 'Todavía no está la lista de días feriados de 2099.'],
		];

		self::assertSame(403, self::ocs($staff, 'POST', self::HOLIDAYS, ['date' => $day, 'name' => 'Feriado', 'scope' => 'local'])['status']);
		self::assertSame(401, self::ocs(null, 'POST', self::HOLIDAYS, ['date' => $day, 'name' => 'Feriado', 'scope' => 'local'])['status']);
		foreach ($refusals as $case => [$fields, $message]) {
			self::assertSame([422, ['message' => $message]], self::answer(self::ocs(self::$officer, 'POST', self::HOLIDAYS, $fields)), $case);
		}
		self::assertSame(100, mb_strlen(self::ocs(self::$officer, 'POST', self::HOLIDAYS, ['date' => $day, 'name' => str_repeat('ñ', 100), 'scope' => 'local'])['data']['holiday']['name']), '100 characters are allowed');
		$id = array_column(self::holidays(self::$officer, self::$year)['holidays'], 'id', 'date')[$day];

		self::assertSame(403, self::ocs($staff, 'POST', self::HOLIDAYS . "/$id/removal")['status']);
		self::removes($id);
		self::assertSame([404, ['message' => 'No encontramos ese día feriado.']], self::answer(self::ocs(self::$officer, 'POST', self::HOLIDAYS . "/$id/removal")), 'removed already');
		self::assertSame([404, ['message' => 'No encontramos ese día feriado.']], self::answer(self::ocs(self::$officer, 'POST', self::HOLIDAYS . '/999999999/removal')));
		self::assertNotSame([], $online, 'the refresh test added an online day');
		self::assertSame([422, ['message' => 'Solo se quitan los días feriados regionales y locales que agregó Recursos Humanos.']],
			self::answer(self::ocs(self::$officer, 'POST', self::HOLIDAYS . "/{$online[0]['id']}/removal")));
		[$code, $output] = self::occExit('recursos_humanos:holidays', '--year=26');
		self::assertSame([2, true], [$code, str_contains($output, 'The year is a YYYY year.')], $output);
	}

	/** @return array{string, string} the week $week from this year's first Monday of October, Monday to Friday */
	private static function week(int $week): array {
		return [self::weekdayOf('october', $week, 0), self::weekdayOf('october', $week, 4)];
	}

	/** @return array{string, int} a fresh person with a complete record, and their Annual leave from $from to $to, approved and Registered */
	private static function registered(string $from, string $to): array {
		$person = self::person();
		self::completes(self::$officer, $person);
		return [$person, self::approvedAndRegistered(self::$officer, self::$director, $person, 'annualLeave', $from, $to)];
	}

	/** @return array<string, mixed> the Request as its person reads it */
	private static function request(string $person, int $id): array {
		return self::ocs($person, 'GET', self::APP . "/requests/$id")['data']['request'];
	}

	/**
	 * «Ajustes» shows the holiday refresh's state $expected within REFRESH_DEADLINE seconds: the web server keeps its own
	 * copy of the app config for a few seconds, so a change occ makes reaches the API late. It reads the list once a
	 * second, so a wait to the deadline stays far below the route's 120 reads a minute.
	 *
	 * @param array{checkedOn: ?string, failedOn: ?string} $expected
	 */
	private static function assertRefreshShows(array $expected, string $message = ''): void {
		$deadline = microtime(true) + self::REFRESH_DEADLINE;
		while (($state = self::holidays(self::$officer, self::$year)['refresh']) !== $expected && microtime(true) < $deadline) {
			sleep(1);
		}
		self::assertSame($expected, $state, $message);
	}

	/** The year the holiday refresh reads: this one, or in December the next. */
	private static function refreshed(): int {
		return self::$year + (substr(self::today(), 5, 2) === '12' ? 1 : 0);
	}

	/** No holiday refresh has run, as far as the app knows. */
	private static function forgetsRefreshes(): void {
		foreach (['holiday_checked_on', 'holiday_failed_on'] as $key) {
			self::occ('config:app:delete', 'recursos_humanos', $key);
		}
	}

	/** HR removes the holiday they added. */
	private static function removes(int $id): void {
		self::assertSame(200, self::ocs(self::$officer, 'POST', self::HOLIDAYS . "/$id/removal")['status']);
	}

	/** The holiday refresh reads the stub at $path, with %d for the year, on $port (the stub's by default). */
	private static function source(string $path, ?int $port = null): void {
		self::occ('config:app:set', 'recursos_humanos', 'holiday_source', sprintf('--value=http://127.0.0.1:%d%s', $port ?? self::$stubPort, $path));
	}

	/**
	 * The stub answers $body, JSON unless it is a string, for $year (this year by default).
	 *
	 * @param array<string, mixed>|string $body
	 */
	private static function serves(array|string $body, ?int $year = null): void {
		$year ??= self::$year;
		file_put_contents(self::$stubDir . "/list/$year.json", is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));
	}

	/** A TCP port on the instance nothing listens on. */
	private static function freePort(): int {
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		if ($socket === false) {
			throw new RuntimeException('no free port');
		}
		$port = (int)substr((string)stream_socket_get_name($socket, false), strrpos((string)stream_socket_get_name($socket, false), ':') + 1);
		fclose($socket);
		return $port;
	}
}
