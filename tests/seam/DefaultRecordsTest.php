<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use OCA\RecursosHumanos\BackgroundJob\DefaultRecords;

/**
 * The default record (recursos-humanos#114): every enabled account has one, made when the account
 * is created, on upgrade, and by the hourly job or its occ command for one still without it.
 */
class DefaultRecordsTest extends SeamTestCase {
	private const HR = 'role-recursos-humanos';

	private static string $officer;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
	}

	public function testANewAccountHasItsRecordAtOnceWithTheDefaultValues(): void {
		$today = self::today();
		$this->inCargo('role-director-cesfam');
		$newcomer = self::person();

		$person = self::recordOf(self::$officer, $newcomer);

		$expected = ['uid' => $newcomer, 'name' => $newcomer, 'regime' => 'estatutoAps', 'jefatura' => null,
			'startDate' => $today, 'priorMonths' => 0, 'shift' => false];
		self::assertSame($expected, array_intersect_key($person, $expected));
		self::assertSame([['regime' => 'estatutoAps', 'from' => $today]], $person['regimes']);
		self::assertSame([['kind' => 'default', 'actor' => ['uid' => '', 'name' => 'La app'], 'regime' => 'estatutoAps',
			'from' => $today, 'startDate' => null, 'priorMonths' => null, 'reason' => null, 'jefatura' => null, 'shift' => null]],
			array_map(static fn (array $step): array => array_diff_key($step, ['at' => 0]), $person['trail']), 'the app made it');
		self::assertSame(5, self::balance($newcomer, 'training')['balance'], 'the grants due by that day');
		// After 1 January the year's Administrative days are HR's to set.
		self::assertSame($today > self::thisYear() . '-01-01' ? ['administrativeDays'] : [], $person['days']['missing']);
		$unpaid = self::asks($newcomer, 'unpaidLeave', $today, $today);
		self::assertSame(201, $unpaid['status'], json_encode($unpaid['data']));
	}

	public function testARecordMadeAfter1JanuaryAsksOnlyTheLeaveTypesThatKeepNoBalanceUntilHrSetsItsDays(): void {
		$year = self::thisYear();
		$this->inCargo('role-director-cesfam');
		[$joiner] = self::withoutRecord(1);
		self::occ('recursos_humanos:default-records', "--date=$year-01-02");
		$day = self::march(2, 1);
		$missing = [422, ['message' => "Recursos Humanos aún no fija tus días administrativos de $year: ingresaste a mitad de año."]];

		foreach (['administrativeDay', 'training', 'annualLeave'] as $type) {
			self::assertSame($missing, self::answer(self::asks($joiner, $type, $day, $day)), $type);
		}
		$unpaid = self::asks($joiner, 'unpaidLeave', $day, $day);

		self::assertSame(201, $unpaid['status'], json_encode($unpaid['data']));
	}

	public function testTheHourlyJobAndItsDatedCommandGiveARecordToEachEnabledAccountWithoutOne(): void {
		$year = self::thisYear();
		[$enabled, $disabled] = self::withoutRecord(2);
		self::occ('user:disable', $disabled);
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::APP . "/people/$enabled")['status'], 'enabled again, without a record');
		$entry = self::entry(self::$officer, $enabled);
		self::assertSame([true, null], [$entry['complete'], $entry['days']], 'no «Falta completar» while it has none');

		self::occ('recursos_humanos:default-records', "--date=$year-01-01");

		$person = self::recordOf(self::$officer, $enabled);
		self::assertSame(["$year-01-01", [], 6], [$person['startDate'], $person['days']['missing'], self::balance($enabled, 'administrativeDay')['balance']]);
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::APP . "/people/$disabled")['status'], 'a disabled account gets none');

		self::occ('user:enable', $disabled);
		self::occ('background-job:execute', self::job(DefaultRecords::class), '--force-execute');

		self::assertSame(self::today(), self::recordOf(self::$officer, $disabled)['startDate']);
		self::assertCount(1, self::recordOf(self::$officer, $enabled)['trail'], 'a record is made once');
	}

	public function testTheUpgradeGivesEveryEnabledAccountItsRecord(): void {
		[$enabled, $disabled] = self::withoutRecord(2);
		self::occ('user:disable', $disabled);

		// Runs the upgrade's repair steps.
		self::occ('maintenance:repair');

		self::assertSame(self::today(), self::recordOf(self::$officer, $enabled)['startDate']);
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::APP . "/people/$disabled")['status']);
	}

	public function testNoRouteCompletesARecord(): void {
		$answer = self::ocs(self::$officer, 'POST', self::APP . '/people',
			['uid' => self::person(), 'startDate' => '2019-03-04', 'regime' => 'estatutoAps', 'regimeFrom' => '2019-03-04']);

		self::assertSame(405, $answer['status'], json_encode($answer['data']));
	}
}
