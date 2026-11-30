<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Overview groups, «Personal» read-only and its totals (recursos-humanos#15): only an
 * administrator picks the Overview groups; their members read every person's record and Request,
 * as HR does, and write nothing; HR and the Overview groups read the days per Leave type of the
 * current month or year, asked, approved, registered and pending, counted by each Request's
 * dates, filterable by Jefatura, without withdrawn Requests or Sick leave. The days asked are in
 * the current month, counted in días corridos, so the totals read the same any day the suite runs.
 */
class OverviewTest extends SeamTestCase {
	private const OVERVIEW_GROUPS = self::APP . '/settings/overview-groups';
	private const ONLY_ADMIN = 'Solo un administrador de Nextcloud elige los grupos con vista general.';

	private static string $officer;
	private static string $admin;
	private static string $member;
	private static string $group;
	private static int $year;
	/** @var array<string, string> what the writes fill in: a colleague's RUT, their pending Request, an account without a record and a Local leave type */
	private static array $writable = [];

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		self::$admin = self::person();
		self::joins(self::$admin, 'admin');
		self::$group = 'vista-general-' . bin2hex(random_bytes(4));
		self::occ('group:add', self::$group);
		self::$member = self::person();
		self::joins(self::$member, self::$group);
		self::assertSame(200, self::ocs(self::$admin, 'POST', self::OVERVIEW_GROUPS, ['groups' => [self::$group]])['status']);
		self::$year = self::thisYear();
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::APP . '/settings/delegation', ['number' => '15', 'date' => self::$year . '-01-01'])['status']);
	}

	public function testOnlyAnAdministratorPicksTheOverviewGroupsAmongNextcloudsGroups(): void {
		$staff = self::person();

		foreach ([self::$officer, self::$member, $staff] as $other) {
			self::assertSame([403, ['message' => self::ONLY_ADMIN]], self::answer(self::ocs($other, 'GET', self::OVERVIEW_GROUPS)));
			self::assertSame([403, ['message' => self::ONLY_ADMIN]], self::answer(self::ocs($other, 'POST', self::OVERVIEW_GROUPS, ['groups' => []])));
		}
		$picked = self::ocs(self::$admin, 'GET', self::OVERVIEW_GROUPS)['data'];
		self::assertSame([['id' => self::$group, 'name' => self::$group]], $picked['groups']);
		self::assertContains(['id' => 'role-recursos-humanos', 'name' => 'role-recursos-humanos'], $picked['choices'], 'every Nextcloud group is a choice');

		self::assertSame([422, ['message' => 'Elige grupos que existan en Nextcloud.']],
			self::answer(self::ocs(self::$admin, 'POST', self::OVERVIEW_GROUPS, ['groups' => [self::$group, 'nobody-' . bin2hex(random_bytes(4))]])));
		self::assertSame([['id' => self::$group, 'name' => self::$group]], self::ocs(self::$admin, 'GET', self::OVERVIEW_GROUPS)['data']['groups'],
			'a refused pick changes nothing');
	}

	public function testAnOverviewGroupMemberHasTheOverviewRoleAndAnAdministratorTheirs(): void {
		$roles = static fn (string $person): array => array_intersect_key(self::ocs($person, 'GET', self::APP . '/me')['data']['roles'],
			['hrOfficer' => 0, 'overview' => 0, 'administrator' => 0]);

		self::assertSame(['hrOfficer' => false, 'overview' => true, 'administrator' => false], $roles(self::$member));
		self::assertSame(['hrOfficer' => false, 'overview' => false, 'administrator' => true], $roles(self::$admin));
		self::assertSame(['hrOfficer' => true, 'overview' => false, 'administrator' => false], $roles(self::$officer));
	}

	public function testAnOverviewGroupMemberReadsEveryonesRecordRequestsAndDaysWithTheirYearsOfService(): void {
		$colleague = self::person();
		$rut = self::completes(self::$officer, $colleague, ['jefatura' => self::person()]);
		$asked = self::asks($colleague, 'administrativeDay', self::march(1, 0), self::march(1, 0))['data']['request']['id'];

		$entry = self::entry(self::$member, $colleague);

		// The record's start date and prior months (SeamTestCase::record) give the Years of service.
		$served = (new DateTimeImmutable('2019-03-04', new DateTimeZone('UTC')))->diff(new DateTimeImmutable(self::today(), new DateTimeZone('UTC')));
		self::assertSame($served->y * 12 + $served->m + 26, $entry['days']['serviceMonths']);
		$administrative = array_column($entry['days']['balances'], null, 'leaveType')['administrativeDay'];
		self::assertSame([6, 5], [$administrative['balance'], $administrative['available']], 'Balance, and Available after the day in flight');
		self::assertSame(200, self::ocs(self::$member, 'GET', self::APP . "/people/$rut")['status']);
		self::assertSame($colleague, self::ocs(self::$member, 'GET', self::APP . "/requests/$asked")['data']['request']['person']['uid']);
		self::assertSame($entry['days'], self::entry(self::$officer, $colleague)['days'], 'HR reads the same days');
	}

	public function testAnOverviewGroupMemberReadsASickLeaveAsAusente(): void {
		$colleague = self::person();
		$rut = self::completes(self::$officer, $colleague);
		$from = self::march(1, 5);
		$to = self::march(2, 1);
		$id = self::recordsSickLeave(self::$officer, ['rut' => $rut, 'from' => $from, 'to' => $to])['data']['request']['id'];

		$read = self::ocs(self::$member, 'GET', self::APP . "/requests/$id")['data']['request'];

		self::assertSame(['leaveType' => 'absent', 'leaveTypeTitle' => 'Ausente', 'from' => $from, 'to' => $to, 'ruleVersions' => [], 'trail' => []],
			array_intersect_key($read, ['leaveType' => 0, 'leaveTypeTitle' => 0, 'from' => 0, 'to' => 0, 'ruleVersions' => 0, 'trail' => 0]));
	}

	public function testAnOverviewGroupMemberEntersNoRequestForAColleague(): void {
		$colleague = self::person();
		$rut = self::completes(self::$officer, $colleague);
		$day = self::march(2, 2);
		$refused = [404, ['message' => 'No encontramos a esa persona entre las que puedes ingresar solicitudes: Recursos Humanos ingresa por cualquiera, y cada jefatura, por las personas a su cargo.']];

		self::assertSame($refused, self::answer(self::sends(self::$member, ['leaveType' => 'administrativeDay', 'from' => $day, 'to' => $day, 'rut' => $rut])));
		self::assertSame($refused, self::answer(self::previews(self::$member, ['from' => $day, 'to' => $day, 'leaveType' => 'administrativeDay', 'rut' => $rut])));
		self::assertSame([], self::ocs(self::$member, 'GET', self::APP . '/requests/on-behalf')['data']['people']);
	}

	/** @return array<string, array{string, string, array<string, mixed>, string}> each write, by method, path (with {rut}, {id} and {localId}) and body, and the refusal it answers */
	public static function writes(): array {
		$hr = 'Solo Recursos Humanos completa y cambia las fichas del personal.';
		$notDecider = 'Esta solicitud no la decides tú: la decide la jefatura directa de la persona, quien la subroga o, sin jefatura, el Director/a.';
		$registers = 'Solo Recursos Humanos registra las solicitudes.';
		$local = 'Solo Recursos Humanos agrega y cambia los permisos locales.';
		return [
			'complete a record' => ['POST', '/people', ['uid' => '{uid}', 'rut' => '{rut}', 'givenNames' => 'Ana', 'surnames' => 'Rojas', 'startDate' => '2019-03-04',
				'regime' => 'estatutoAps', 'regimeFrom' => '2019-03-04'], $hr],
			'change a Regime' => ['POST', '/people/{rut}/regimes', ['regime' => 'honorarios', 'from' => '2020-01-01', 'reason' => 'Cambio'], $hr],
			'correct a start date' => ['POST', '/people/{rut}/start-date', ['startDate' => '2018-03-04', 'reason' => 'Corrección'], $hr],
			'correct a Balance' => ['POST', '/people/{rut}/corrections', ['leaveType' => 'annualLeave', 'period' => 2020, 'days' => 1, 'reason' => 'Corrección'], $hr],
			'set Administrative days' => ['POST', '/people/{rut}/administrative-days', ['days' => 3], $hr],
			'assign a Jefatura' => ['POST', '/people/{rut}/jefatura', ['jefatura' => ''], $hr],
			'name a Stand-in' => ['POST', '/people/{rut}/stand-ins', ['standIn' => '{uid}', 'from' => '2020-01-01', 'to' => '2020-01-02'], $hr],
			'record a Sick leave' => ['POST', '/sick-leaves', ['rut' => '{rut}', 'from' => '2020-01-01', 'to' => '2020-01-02'], 'Solo Recursos Humanos registra las licencias médicas.'],
			'approve' => ['POST', '/requests/{id}/approval', [], $notDecider],
			'reject' => ['POST', '/requests/{id}/rejection', ['reason' => 'No'], $notDecider],
			'acknowledge an Absence notice' => ['POST', '/requests/{id}/acknowledgement', [], $notDecider],
			'confirm a Cancellation' => ['POST', '/requests/{id}/cancellation/confirmation', [], $notDecider],
			'not confirm a Cancellation' => ['POST', '/requests/{id}/cancellation/non-confirmation', ['reason' => 'No'], $notDecider],
			'register' => ['POST', '/requests/{id}/registration', [], $registers],
			'register outside' => ['POST', '/requests/{id}/outside-registration', ['documentNumber' => '1', 'documentDate' => '2020-01-01'], $registers],
			'register a Cancellation' => ['POST', '/requests/{id}/cancellation/registration', [], $registers],
			'adjust' => ['POST', '/requests/{id}/adjustment', ['days' => 1, 'reason' => 'Turno'], $registers],
			'withdraw' => ['POST', '/requests/{id}/withdrawal', [], 'Solo la persona de la solicitud desiste de ella o pide su anulación.'],
			'ask a Cancellation' => ['POST', '/requests/{id}/cancellation', [], 'Solo la persona de la solicitud desiste de ella o pide su anulación.'],
			'record the Delegation' => ['POST', '/settings/delegation', ['number' => '1', 'date' => '2020-01-01'], 'Solo Recursos Humanos registra la delegación.'],
			'add a Local leave type' => ['POST', '/local-leave-types', ['name' => 'Otro', 'measure' => 'days', 'unit' => 'habiles', 'perYear' => 1], $local],
			'change a Local leave type' => ['POST', '/local-leave-types/{localId}/versions', ['perYear' => 2, 'from' => self::thisYear() . '-12-31'], $local],
			'pick the Overview groups' => ['POST', '/settings/overview-groups', ['groups' => []], self::ONLY_ADMIN],
		];
	}

	/**
	 * @dataProvider writes
	 * @param array<string, mixed> $body
	 */
	public function testAnOverviewGroupMemberWritesNothing(string $method, string $path, array $body, string $refusal): void {
		// One colleague, their pending Request, an account without a record and a Local leave type serve every write, as each is refused.
		if (self::$writable === []) {
			$colleague = self::person();
			$rut = self::completes(self::$officer, $colleague, ['jefatura' => self::person()]);
			$id = self::asks($colleague, 'administrativeDay', self::march(1, 1), self::march(1, 1))['data']['request']['id'];
			$localId = self::ocs(self::$officer, 'POST', self::APP . '/local-leave-types',
				['name' => 'Permiso sin escritura ' . bin2hex(random_bytes(4)), 'measure' => 'days', 'unit' => 'habiles', 'perYear' => 1])['data']['localLeaveType']['id'];
			self::$writable = ['{rut}' => $rut, '{id}' => (string)$id, '{uid}' => self::person(), '{localId}' => $localId];
		}
		$fill = static fn (string $text): string => strtr($text, self::$writable);

		$answer = self::ocs(self::$member, $method, self::APP . $fill($path), array_map(static fn (mixed $value): mixed => is_string($value) ? $fill($value) : $value, $body));

		self::assertSame([403, ['message' => $refusal]], self::answer($answer));
		self::assertSame('pending', self::ocs(self::$officer, 'GET', self::APP . '/requests/' . self::$writable['{id}'])['data']['request']['state'], 'the Request is as it was');
		self::assertNull(self::ocs(self::$writable['{uid}'], 'GET', self::APP . '/me')['data']['person'], 'no record was written');
	}

	public function testTotalsCountTheDaysOfEachLeaveTypeByTheRequestsDatesPerJefaturaWithoutWithdrawnOnesOrSickLeave(): void {
		$jefatura = self::person();
		$other = self::person();
		$person = self::person();
		$rut = self::completes(self::$officer, $person, ['jefatura' => $jefatura]);
		$colleague = self::person();
		self::completes(self::$officer, $colleague, ['jefatura' => $other]);
		$type = self::ocs(self::$officer, 'POST', self::APP . '/local-leave-types',
			['name' => 'Permiso de totales ' . bin2hex(random_bytes(4)), 'measure' => 'days', 'unit' => 'corridos', 'perYear' => 60])['data']['localLeaveType']['id'];
		$day = self::dayOfThisMonth(...);
		// Two of its four days in this month: the other two are in the next month, or in the previous one in December.
		[$spanFrom, $spanTo] = self::monthEdge();
		self::approved($jefatura, $person, $type, $spanFrom, $spanTo);
		self::asks($person, $type, $day(10), $day(11));
		self::approved($jefatura, $person, $type, $day(12), $day(13));
		$registered = self::approved($jefatura, $person, $type, $day(14), $day(15));
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::APP . "/requests/$registered/registration")['status']);
		$withdrawn = self::asks($person, $type, $day(16), $day(17))['data']['request']['id'];
		self::assertSame(201, self::ocs($person, 'POST', self::APP . "/requests/$withdrawn/withdrawal")['status']);
		$rejected = self::asks($person, $type, $day(18), $day(19))['data']['request']['id'];
		self::assertSame(201, self::ocs($jefatura, 'POST', self::APP . "/requests/$rejected/rejection", ['reason' => 'Falta personal'])['status']);
		self::asks($colleague, $type, $day(20), $day(21));
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['rut' => $rut, 'from' => $day(22), 'to' => $day(23)])['status']);

		$totals = static fn (string $viewer, string $query): array => array_column(self::ocs($viewer, 'GET', self::APP . "/totals?$query")['data']['totals'], null, 'leaveType');

		$month = $totals(self::$officer, "period=month&jefatura=$jefatura");
		self::assertSame(['leaveType' => $type, 'measure' => 'days', 'asked' => 10, 'approved' => 6, 'registered' => 2, 'pending' => 2],
			array_diff_key($month[$type], ['leaveTypeTitle' => 0]), 'asked: all but the withdrawn one; the span counts its two days in the month');
		self::assertArrayNotHasKey('sickLeave', $month);
		self::assertSame(['asked' => 12, 'approved' => 8, 'registered' => 2, 'pending' => 2],
			array_intersect_key($totals(self::$officer, "period=year&jefatura=$jefatura")[$type], ['asked' => 0, 'approved' => 0, 'registered' => 0, 'pending' => 0]));
		self::assertSame(['asked' => 12, 'pending' => 4], array_intersect_key($totals(self::$member, 'period=month')[$type], ['asked' => 0, 'pending' => 0]),
			'an Overview group member reads every Jefatura\'s');
		self::assertSame(['asked' => 2, 'pending' => 2], array_intersect_key($totals(self::$member, "period=month&jefatura=$other")[$type], ['asked' => 0, 'pending' => 0]));
		self::assertSame(['asked' => 0, 'approved' => 0, 'registered' => 0, 'pending' => 0],
			array_intersect_key($totals(self::$officer, "period=month&jefatura=$person")[$type], ['asked' => 0, 'approved' => 0, 'registered' => 0, 'pending' => 0]),
			'a Jefatura of nobody: every Leave type, at zero');
	}

	public function testTotalsAreReadOnlyByHrAndTheOverviewGroupsForTheMonthOrTheYear(): void {
		$jefatura = self::person();
		$staff = self::person();
		self::completes(self::$officer, $staff, ['jefatura' => $jefatura]);

		foreach ([$staff, $jefatura, self::$admin] as $other) {
			self::assertSame([403, ['message' => 'Solo Recursos Humanos y los grupos con vista general ven los totales.']],
				self::answer(self::ocs($other, 'GET', self::APP . '/totals?period=month')));
		}
		foreach (['', 'period=week', 'period=MONTH'] as $query) {
			self::assertSame([422, ['message' => 'Elige el periodo: el mes o el año en curso.']], self::answer(self::ocs(self::$officer, 'GET', self::APP . "/totals?$query")), $query);
		}
		$month = self::ocs(self::$member, 'GET', self::APP . '/totals?period=month')['data'];
		$today = new DateTimeImmutable(self::today(), new DateTimeZone('UTC'));
		self::assertSame(['month', $today->format('Y-m-01'), $today->format('Y-m-t')], [$month['period'], $month['from'], $month['to']]);
		$year = self::ocs(self::$officer, 'GET', self::APP . '/totals?period=year')['data'];
		self::assertSame(['year', self::$year . '-01-01', self::$year . '-12-31'], [$year['period'], $year['from'], $year['to']]);
		self::assertSame(['annualLeave', 'administrativeDay'], array_slice(array_column($year['totals'], 'leaveType'), 0, 2), 'the Leave types in «Nueva solicitud»\'s order');
	}

	/** Day $day of the current month. */
	private static function dayOfThisMonth(int $day): string {
		return substr(self::today(), 0, 8) . sprintf('%02d', $day);
	}

	/**
	 * Four days across the current month's edge within this year: its last two and the next
	 * month's first two, or, in December, November's last two and December's first two.
	 *
	 * @return array{string, string}
	 */
	private static function monthEdge(): array {
		$first = new DateTimeImmutable(self::dayOfThisMonth(1), new DateTimeZone('UTC'));
		$edge = $first->format('m') === '12' ? $first : $first->modify('+1 month');
		return [$edge->modify('-2 day')->format('Y-m-d'), $edge->modify('+1 day')->format('Y-m-d')];
	}
}
