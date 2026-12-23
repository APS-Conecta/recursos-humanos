<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * «Personal» and «Completar ficha» (recursos-humanos#3): HR completes each person's record, keyed
 * by their account (ADR 0007); an account without one is «Falta completar»; a Regime change is a new
 * dated line; only HR writes, and nobody else reads anyone's record but their own.
 */
class PeopleTest extends SeamTestCase {
	private const PEOPLE = '/apps/recursos_humanos/api/v1/people';
	private const HR = 'role-recursos-humanos';

	private static string $officer;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
	}

	public function testANewAccountAppearsInPersonalAsFaltaCompletar(): void {
		$newcomer = self::person();

		$entry = self::entry(self::$officer, $newcomer);

		self::assertSame(['uid' => $newcomer, 'name' => $newcomer, 'cargos' => [], 'complete' => false,
			'regime' => null, 'jefatura' => null, 'director' => false, 'days' => null], $entry);
		self::assertSame([self::HR], self::entry(self::$officer, self::$officer)['cargos'], 'a cargo is what «Personal» searches by');
	}

	public function testARecordIsCompletedWithTheAccountsNameAndNoNombresApellidosNorRut(): void {
		$staff = self::person();
		$name = self::renames($staff, 'María José Soto');
		$jefatura = self::person();

		$answer = self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff,
			['jefatura' => $jefatura, 'shift' => true]));

		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		$person = self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . $staff)['data']['person'];
		$expected = ['uid' => $staff, 'name' => $name, 'complete' => true, 'regime' => 'estatutoAps',
			'jefatura' => ['uid' => $jefatura, 'name' => $jefatura], 'startDate' => '2019-03-04', 'priorMonths' => 26, 'shift' => true];
		self::assertSame($expected, array_intersect_key($person, $expected));
		foreach (['rut', 'givenNames', 'surnames'] as $gone) {
			self::assertArrayNotHasKey($gone, $person);
		}
		self::assertSame([['regime' => 'estatutoAps', 'from' => '2019-03-04']], $person['regimes']);
		self::assertSame([['kind' => 'completed', 'actor' => ['uid' => self::$officer, 'name' => self::$officer], 'regime' => 'estatutoAps',
			'from' => '2019-03-04', 'startDate' => null, 'priorMonths' => null, 'reason' => null, 'jefatura' => null, 'shift' => null]], array_map(static fn (array $step): array => array_diff_key($step, ['at' => 0]), $person['trail']));
		self::assertTrue(self::entry(self::$officer, $staff)['complete'], 'a complete record is no longer «Falta completar»');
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

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function refusedRecords(): array {
		return [
			'no start date' => [['startDate' => '2019-02-30'], 'Elige la fecha de ingreso.'],
			'negative prior service' => [['priorMonths' => -1], 'El servicio público anterior va en meses: un número entero desde 0.'],
			'no Regime' => [['regime' => 'contrata'], 'Elige el régimen: Estatuto APS u Honorarios / sin derecho.'],
			'no Regime date' => [['regimeFrom' => ''], 'Elige la fecha desde la que rige el régimen.'],
			'a Regime from after the start date' => [['regimeFrom' => '2019-03-05'], 'El régimen debe regir desde la fecha de ingreso o antes.'],
			'an unknown Jefatura' => [['jefatura' => self::nobody()], 'Esa jefatura no es una cuenta del establecimiento.'],
		];
	}

	/**
	 * @dataProvider refusedRecords
	 * @param array<string, mixed> $change
	 */
	public function testAnIncompleteOrWrongRecordIsRefusedWithTheReason(array $change, string $reason): void {
		$staff = self::person();

		$answer = self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff, $change));

		self::assertSame([422, $reason], [$answer['status'], $answer['data']['message'] ?? null]);
	}

	public function testAPersonIsNotTheirOwnJefatura(): void {
		$staff = self::person();

		$answer = self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff, ['jefatura' => $staff]));

		self::assertSame([422, 'Una persona no puede ser su propia jefatura.'], [$answer['status'], $answer['data']['message']]);
	}

	public function testARecordIsCompletedOnce(): void {
		$staff = self::person();
		self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff));

		$answer = self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff));

		self::assertSame([422, 'Esta persona ya tiene su ficha completa.'], [$answer['status'], $answer['data']['message']]);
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
		$staff = self::person();
		// The mockup's «Javiera Morales»: on honorarios before her start date under the Estatuto APS.
		self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff,
			['startDate' => '2025-07-01', 'regime' => 'honorarios', 'regimeFrom' => '2024-01-02']));

		$answer = self::ocs(self::$officer, 'POST', self::PEOPLE . "/$staff/regimes",
			['regime' => 'estatutoAps', 'from' => '2025-07-01', 'reason' => 'Decreto de nombramiento N° 845.']);

		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		$person = self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . $staff)['data']['person'];
		self::assertSame([['regime' => 'honorarios', 'from' => '2024-01-02'], ['regime' => 'estatutoAps', 'from' => '2025-07-01']], $person['regimes']);
		self::assertSame('estatutoAps', $person['regime'], 'the line in force today');
		self::assertSame(['kind' => 'regime', 'actor' => ['uid' => self::$officer, 'name' => self::$officer], 'regime' => 'estatutoAps',
			'from' => '2025-07-01', 'startDate' => null, 'priorMonths' => null, 'reason' => 'Decreto de nombramiento N° 845.', 'jefatura' => null, 'shift' => null], array_diff_key($person['trail'][0], ['at' => 0]), 'newest first');
		self::assertSame('completed', $person['trail'][1]['kind']);
	}

	public function testARegimeLineInTheFutureIsNotYetInForce(): void {
		$staff = self::person();
		self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff, ['regime' => 'honorarios']));

		self::ocs(self::$officer, 'POST', self::PEOPLE . "/$staff/regimes", ['regime' => 'estatutoAps', 'from' => '2099-01-01', 'reason' => 'Nombramiento futuro.']);

		self::assertSame('honorarios', self::entry(self::$officer, $staff)['regime']);
	}

	public function testARegimeChangeNeedsAReasonADifferentRegimeAndAnAvailableDate(): void {
		$staff = self::person();
		self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff));
		$path = self::PEOPLE . "/$staff/regimes";

		$noReason = self::ocs(self::$officer, 'POST', $path, ['regime' => 'honorarios', 'from' => '2025-01-01', 'reason' => ' ']);
		$sameDate = self::ocs(self::$officer, 'POST', $path, ['regime' => 'honorarios', 'from' => '2019-03-04', 'reason' => 'Cambio de contrato.']);
		$sameRegime = self::ocs(self::$officer, 'POST', $path, ['regime' => 'estatutoAps', 'from' => '2025-01-01', 'reason' => 'Cambio de contrato.']);
		$beforeFirst = self::ocs(self::$officer, 'POST', $path, ['regime' => 'honorarios', 'from' => '2019-03-03', 'reason' => 'Cambio de contrato.']);

		self::assertSame([422, 'Escribe el motivo: queda en el recorrido de la ficha.'], [$noReason['status'], $noReason['data']['message']]);
		self::assertSame([422, 'Ya hay un régimen desde esa fecha.'], [$sameDate['status'], $sameDate['data']['message']]);
		self::assertSame([422, 'Ese ya es su régimen en esa fecha.'], [$sameRegime['status'], $sameRegime['data']['message']]);
		self::assertSame([422, 'Esa fecha es anterior al primer régimen de la ficha.'], [$beforeFirst['status'], $beforeFirst['data']['message']], 'the first line starts the record');
		self::assertCount(1, self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . $staff)['data']['person']['regimes']);
	}

	public function testAStaffMemberReadsOnlyTheirOwnRecord(): void {
		$staff = self::person();
		$colleague = self::person();
		self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff));
		self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($colleague));

		self::assertSame([$staff], array_column(self::ocs($staff, 'GET', self::PEOPLE)['data']['people'], 'uid'));
		self::assertSame(200, self::ocs($staff, 'GET', self::PEOPLE . '/' . $staff)['status']);
		self::assertSame(404, self::ocs($staff, 'GET', self::PEOPLE . '/' . $colleague)['status'], 'the same answer as an account nobody has');
	}

	public function testOnlyHrWrites(): void {
		$staff = self::person();
		self::ocs(self::$officer, 'POST', self::PEOPLE, self::record($staff));
		$director = self::person();
		self::joins($director, 'role-director-cesfam');
		$newcomer = self::person();

		foreach ([$staff, $director] as $caller) {
			$complete = self::ocs($caller, 'POST', self::PEOPLE, self::record($newcomer));
			$regime = self::ocs($caller, 'POST', self::PEOPLE . "/$staff/regimes", ['regime' => 'honorarios', 'from' => '2025-01-01', 'reason' => 'Cambio.']);
			$shift = self::ocs($caller, 'POST', self::PEOPLE . "/$staff/shift", ['shift' => true]);

			self::assertSame([403, 'Solo Recursos Humanos completa y cambia las fichas del personal.'], [$complete['status'], $complete['data']['message']], $caller);
			self::assertSame(403, $regime['status'], $caller);
			self::assertSame(403, $shift['status'], $caller);
		}
		self::assertFalse(self::entry(self::$officer, $newcomer)['complete']);
		$person = self::ocs(self::$officer, 'GET', self::PEOPLE . '/' . $staff)['data']['person'];
		self::assertCount(1, $person['regimes']);
		self::assertFalse($person['shift']);
	}

	public function testTheRecordsNameFollowsTheAccountsAndStaysOnceItIsDeleted(): void {
		$renamedBefore = self::person();
		$before = self::renames($renamedBefore, 'Rosa Elena Fuentes');
		self::completes(self::$officer, $renamedBefore);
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
}
