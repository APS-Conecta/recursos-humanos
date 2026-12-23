<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * «Personal» (recursos-humanos#3): each account's record, keyed by the account (ADR 0007), which HR
 * corrects (the default record itself is DefaultRecordsTest's); a Regime change is a new dated line,
 * or the new Regime of the line that began on the start date; only HR writes, and nobody else reads
 * anyone's record but their own.
 */
class PeopleTest extends SeamTestCase {
	private const PEOPLE = '/apps/recursos_humanos/api/v1/people';
	private const HR = 'role-recursos-humanos';

	private static string $officer;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
	}

	public function testARecordShowsItsCorrectionsWithTheAccountsNameAndNoNombresApellidosNorRut(): void {
		$staff = self::person();
		$name = self::renames($staff, 'María José Soto');
		$jefatura = self::person();

		self::completes(self::$officer, $staff, ['jefatura' => $jefatura, 'shift' => true]);

		$person = self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . $staff)['data']['person'];
		$expected = ['uid' => $staff, 'name' => $name, 'regime' => 'estatutoAps',
			'jefatura' => ['uid' => $jefatura, 'name' => $jefatura], 'startDate' => '2019-03-04', 'priorMonths' => 26, 'shift' => true];
		self::assertSame($expected, array_intersect_key($person, $expected));
		foreach (['rut', 'givenNames', 'surnames'] as $gone) {
			self::assertArrayNotHasKey($gone, $person);
		}
		self::assertSame([self::HR], self::entry(self::$officer, self::$officer)['cargos'], 'a cargo is what «Personal» searches by');
	}

	/** An account id may carry a space and an @, which a path segment escapes. */
	public function testAPersonIsAddressedByTheirAccountId(): void {
		$staff = self::person('ana maria@cesfam');
		self::completes(self::$officer, $staff);

		$answer = self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . rawurlencode($staff));

		self::assertSame([200, $staff], [$answer['status'], $answer['data']['person']['uid'] ?? null]);
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . self::nobody())['status'], 'an account nobody has');
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::PEOPLE . '/12.345.678-5')['status'], 'a RUT names nobody');
	}

	public function testAPersonIsNotTheirOwnJefatura(): void {
		$staff = self::person();

		$answer = self::ocs(self::$officer, 'POST', self::PEOPLE . "/$staff/jefatura", ['jefatura' => $staff]);

		self::assertSame([422, 'Una persona no puede ser su propia jefatura.'], [$answer['status'], $answer['data']['message']]);
	}

	public function testHrChangesTheShiftAndTheTrailNamesWhoAndWhen(): void {
		$staff = self::staff(self::$officer);
		$from = time();
		foreach ([true, false] as $shift) {
			$changed = self::ocs(self::$officer, 'POST', self::PEOPLE . "/$staff/shift", ['shift' => $shift]);
			self::assertSame(201, $changed['status'], json_encode($changed['data']));
			self::assertSame($shift, $changed['data']['person']['shift']);

			$person = self::ocs($staff, 'GET', self::PEOPLE . '/' . $staff)['data']['person'];
			self::assertSame($shift, $person['shift']);
			$step = $person['trail'][0];
			self::assertSame(['shift', self::$officer, $shift], [$step['kind'], $step['actor']['uid'], $step['shift']], 'newest first');
			self::assertEqualsWithDelta($from, $step['at'], 60);
		}
		self::assertSame(404, self::ocs(self::$officer, 'POST', self::PEOPLE . '/' . self::nobody() . '/shift', ['shift' => true])['status']);
	}

	public function testARegimeChangeIsANewDatedLineAndTheEarlierLinesStay(): void {
		$staff = self::staff(self::$officer);

		$answer = self::changes($staff, 'regimes', ['regime' => 'honorarios', 'from' => '2025-07-01', 'reason' => 'Decreto de nombramiento N° 845.']);

		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		$person = self::read($staff);
		self::assertSame([['regime' => 'estatutoAps', 'from' => '2019-03-04'], ['regime' => 'honorarios', 'from' => '2025-07-01']], $person['regimes']);
		self::assertSame('honorarios', $person['regime'], 'the line in force today');
		self::assertSame(['kind' => 'regime', 'actor' => ['uid' => self::$officer, 'name' => self::$officer], 'regime' => 'honorarios',
			'from' => '2025-07-01', 'startDate' => null, 'priorMonths' => null, 'reason' => 'Decreto de nombramiento N° 845.', 'jefatura' => null, 'shift' => null], array_diff_key($person['trail'][0], ['at' => 0]), 'newest first');
		self::assertSame('default', end($person['trail'])['kind']);
	}

	public function testARegimeLineInTheFutureIsNotYetInForce(): void {
		$staff = self::staff(self::$officer);

		self::changes($staff, 'regimes', ['regime' => 'honorarios', 'from' => '2099-01-01', 'reason' => 'Nombramiento futuro.']);

		self::assertSame('estatutoAps', self::entry(self::$officer, $staff)['regime']);
	}

	public function testARegimeChangeDatedOnTheStartDateReplacesTheRegimeOfTheLineThatBeganThen(): void {
		$staff = self::staff(self::$officer);
		$change = ['regime' => 'honorarios', 'from' => '2019-03-04', 'reason' => 'Siempre estuvo a honorarios.'];
		$preview = self::ocs(self::$officer, 'GET', self::PEOPLE . "/$staff/regimes/recount?" . http_build_query(array_slice($change, 0, 2)));

		$answer = self::changes($staff, 'regimes', $change);

		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		$person = self::read($staff);
		self::assertSame([['regime' => 'honorarios', 'from' => '2019-03-04']], $person['regimes']);
		self::assertSame(['regime', 'honorarios', '2019-03-04', 'Siempre estuvo a honorarios.'],
			[$person['trail'][0]['kind'], $person['trail'][0]['regime'], $person['trail'][0]['from'], $person['trail'][0]['reason']]);
		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertContains(['annualLeave', -15], array_map(static fn (array $line): array => [$line['leaveType'], $line['days']], $preview['data']['recount']));
		self::assertSame([0, 0, 0], self::legal(array_column($person['days']['balances'], 'balance')), 'the Recount takes what the Estatuto APS granted');
	}

	public function testAStartDateCorrectionMovesTheRegimeLineThatBeganOnTheOldStartDate(): void {
		$staff = self::person();
		$preview = self::ocs(self::$officer, 'GET', self::PEOPLE . "/$staff/start-date/recount?startDate=2019-03-04");

		$answer = self::changes($staff, 'start-date', ['startDate' => '2019-03-04', 'reason' => 'Decreto de nombramiento.']);

		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		self::assertSame([['regime' => 'estatutoAps', 'from' => '2019-03-04']], self::read($staff)['regimes']);
		self::assertContains(['annualLeave', 15], array_map(static fn (array $line): array => [$line['leaveType'], $line['days']], $preview['data']['recount']),
			'the preview counts with the moved line');
	}

	public function testAStartDateCorrectionMovesNoLaterLineNorTheFirstPastTheNextOneOrOneThatBeganLater(): void {
		$staff = self::staff(self::$officer);
		$next = self::thisYear() . '-01-01';
		self::changes($staff, 'regimes', ['regime' => 'honorarios', 'from' => $next, 'reason' => 'Cambio de contrato.']);
		$lines = [['regime' => 'estatutoAps', 'from' => '2019-03-04'], ['regime' => 'honorarios', 'from' => $next]];

		self::changes($staff, 'start-date', ['startDate' => '2018-03-05', 'reason' => 'Corrección.']);

		$moved = [['regime' => 'estatutoAps', 'from' => '2018-03-05'], $lines[1]];
		self::assertSame($moved, self::read($staff)['regimes'], 'the later line stays');

		self::changes($staff, 'start-date', ['startDate' => self::thisYear() . '-02-01', 'reason' => 'Corrección.']);

		self::assertSame($moved, self::read($staff)['regimes'], 'a first line stays before the next one');

		self::changes($staff, 'start-date', ['startDate' => '2017-03-06', 'reason' => 'Corrección.']);

		self::assertSame($moved, self::read($staff)['regimes'], 'a line that did not begin on the old start date stays');
	}

	public function testARegimeChangeNeedsAReasonADifferentRegimeAndAnAvailableDate(): void {
		$staff = self::staff(self::$officer);
		self::changes($staff, 'regimes', ['regime' => 'honorarios', 'from' => '2025-01-01', 'reason' => 'Cambio de contrato.']);
		$refusal = static function (array $change) use ($staff): array {
			$answer = self::changes($staff, 'regimes', $change + ['reason' => 'Cambio de contrato.']);
			return [$answer['status'], $answer['data']['message'] ?? null];
		};

		self::assertSame([422, 'Escribe el motivo: queda en el recorrido de la ficha.'], $refusal(['regime' => 'estatutoAps', 'from' => '2025-06-01', 'reason' => ' ']));
		self::assertSame([422, 'Ya hay un régimen desde esa fecha.'], $refusal(['regime' => 'estatutoAps', 'from' => '2025-01-01']));
		self::assertSame([422, 'Ese ya es su régimen en esa fecha.'], $refusal(['regime' => 'estatutoAps', 'from' => '2019-03-04']), 'on the start date too');
		self::assertSame([422, 'Esa fecha es anterior al primer régimen de la ficha.'], $refusal(['regime' => 'honorarios', 'from' => '2019-03-03']), 'the first line starts the record');
		self::assertCount(2, self::read($staff)['regimes']);
	}

	public function testAStaffMemberReadsOnlyTheirOwnRecord(): void {
		$staff = self::person();
		$colleague = self::person();
		self::assertSame([$staff], array_column(self::ocs($staff, 'GET', self::PEOPLE)['data']['people'], 'uid'));
		self::assertSame(200, self::ocs($staff, 'GET', self::PEOPLE . '/' . $staff)['status']);
		self::assertSame(404, self::ocs($staff, 'GET', self::PEOPLE . '/' . $colleague)['status'], 'the same answer as an account nobody has');
	}

	public function testOnlyHrWrites(): void {
		$staff = self::person();
		$director = self::person();
		self::joins($director, 'role-director-cesfam');

		foreach ([$staff, $director] as $caller) {
			$start = self::ocs($caller, 'POST', self::PEOPLE . "/$staff/start-date", ['startDate' => '2019-03-04', 'reason' => 'Cambio.']);
			$regime = self::ocs($caller, 'POST', self::PEOPLE . "/$staff/regimes", ['regime' => 'honorarios', 'from' => self::today(), 'reason' => 'Cambio.']);
			$shift = self::ocs($caller, 'POST', self::PEOPLE . "/$staff/shift", ['shift' => true]);

			self::assertSame([403, 'Solo Recursos Humanos completa y cambia las fichas del personal.'], [$start['status'], $start['data']['message']], $caller);
			self::assertSame(403, $regime['status'], $caller);
			self::assertSame(403, $shift['status'], $caller);
		}
		$person = self::read($staff);
		self::assertSame([self::today(), 1, false], [$person['startDate'], count($person['regimes']), $person['shift']]);
	}

	public function testTheRecordsNameFollowsTheAccountsAndStaysOnceItIsDeleted(): void {
		$renamedBefore = self::person();
		$before = self::renames($renamedBefore, 'Rosa Elena Fuentes');
		$renamedAfter = self::staff(self::$officer);
		$after = self::renames($renamedAfter, 'Tomás Muñoz');
		self::assertSame($after, self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . $renamedAfter)['data']['person']['name']);

		$team = self::person();
		self::completes(self::$officer, $team, ['jefatura' => $renamedAfter]);

		foreach ([$renamedBefore => $before, $renamedAfter => $after] as $uid => $name) {
			self::deletes($uid);

			self::assertSame($name, self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . $uid)['data']['person']['name']);
			self::assertSame($name, self::entry(self::$officer, $uid)['name'], '«Personal» keeps the last name');
		}
		self::assertSame($after, self::entry(self::$officer, $team)['jefatura']['name'], 'and so does whoever names the account');
	}

	public function testTheDatabaseKeepsNoRutNorTypedNames(): void {
		$table = json_decode(self::occ('db:schema:export', 'oc_rh_people', '--output=json'), true, flags: JSON_THROW_ON_ERROR)['oc_rh_people'];

		self::assertArrayHasKey('uid', $table['columns']);
		self::assertArrayHasKey('name', $table['columns']);
		foreach (['rut', 'given_names', 'surnames'] as $gone) {
			self::assertArrayNotHasKey($gone, $table['columns']);
		}
		self::assertArrayNotHasKey('rh_people_rut', $table['indexes']);
	}

	public function testNobodyReadsPeopleWithoutSigningIn(): void {
		self::assertSame(401, self::ocs(null, 'GET', self::PEOPLE)['status']);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{status: int, data: mixed} HR's write on the person's record
	 */
	private static function changes(string $uid, string $route, array $body): array {
		return self::ocs(self::$officer, 'POST', self::PEOPLE . "/$uid/$route", $body);
	}

	/** @return array<string, mixed> the record as HR reads it */
	private static function read(string $uid): array {
		return self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . $uid)['data']['person'];
	}
}
