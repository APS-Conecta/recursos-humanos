<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * The audit log (recursos-humanos#23, story 79): each decision, registration, correction,
 * Recount, Stand-in, Delegation and settings change leaves exactly one line in Nextcloud's audit
 * log, with the account that acted and the ids it acted on; a person's own asks leave none.
 * The holiday is in November's third week, where no other class asks for days; a Request an
 * earlier run left there is recounted too.
 */
class AuditLogTest extends SeamTestCase {
	private const RECORD = '/^Recursos Humanos: %s in record \d+$/';

	private static string $officer;
	private static string $director;
	private static int $year;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		self::$director = self::person();
		self::joins(self::$director, 'role-director-cesfam');
		self::$year = self::thisYear();
	}

	public function testEachDecisionAndRegistrationLeavesOneLineAndAnAskOrARefusalNone(): void {
		$person = self::staff(self::$officer);
		$end = self::auditLogEnd();
		$id = self::asks($person, 'annualLeave', self::march(1, 0), self::march(1, 4))['data']['request']['id'];
		$rejected = self::asks($person, 'administrativeDay', self::march(2, 0), self::march(2, 0))['data']['request']['id'];
		self::assertSame([], self::audited($end), 'an ask is no audited action');
		$end = self::auditLogEnd();
		self::assertSame(403, self::ocs(self::$officer, 'POST', self::APP . "/requests/$id/approval")['status']);
		self::assertSame([], self::audited($end), 'a refused decision leaves no line');

		self::assertSame([[self::$director, self::AUDIT_LINE . "Request $id approved"]], self::after(self::$director, 'POST', "/requests/$id/approval"));
		self::assertSame([[self::$officer, self::AUDIT_LINE . "Request $id registered"]], self::after(self::$officer, 'POST', "/requests/$id/registration"));
		self::assertSame([[self::$director, self::AUDIT_LINE . "Request $rejected rejected"]],
			self::after(self::$director, 'POST', "/requests/$rejected/rejection", ['reason' => 'Turno de urgencia']));
		$end = self::auditLogEnd();
		$sick = self::recordsSickLeave(self::$officer, ['rut' => self::entry(self::$officer, $person)['rut'], 'from' => self::march(2, 1), 'to' => self::march(2, 2)]);
		self::assertSame([[self::$officer, self::AUDIT_LINE . 'Request ' . $sick['data']['request']['id'] . ' registered']], self::audited($end));
	}

	public function testEachCancellationDecisionAndItsRegistrationLeaveOneLine(): void {
		$person = self::staff(self::$officer);
		$next = self::$year + 1;
		self::occ('recursos_humanos:grants', "--date=$next-01-01");
		$id = self::approved(self::$director, $person, 'administrativeDay', self::march(1, 0, $next), self::march(1, 0, $next));
		$cancellation = "/requests/$id/cancellation";

		self::assertSame([], self::after($person, 'POST', $cancellation), 'asking is no audited action');
		self::assertSame([[self::$director, self::AUDIT_LINE . "Request $id cancellation not confirmed"]],
			self::after(self::$director, 'POST', "$cancellation/non-confirmation", ['reason' => 'Sin reemplazo']));
		self::after($person, 'POST', $cancellation);
		self::assertSame([[self::$director, self::AUDIT_LINE . "Request $id cancellation confirmed"]], self::after(self::$director, 'POST', "$cancellation/confirmation"));
		self::assertSame([[self::$officer, self::AUDIT_LINE . "Request $id cancellation registered"]], self::after(self::$officer, 'POST', "$cancellation/registration"));
	}

	public function testAShiftAdjustmentLeavesOneLine(): void {
		$person = self::person();
		self::completes(self::$officer, $person, ['shift' => true]);
		$id = self::approved(self::$director, $person, 'annualLeave', self::march(1, 0), self::march(1, 4));

		self::assertSame([[self::$officer, self::AUDIT_LINE . "Request $id days adjusted"]],
			self::after(self::$officer, 'POST', "/requests/$id/adjustment", ['days' => 4, 'reason' => 'Turno de cuarto turno']));
	}

	public function testEachCorrectionOfARecordLeavesOneLine(): void {
		$person = self::person();
		$rut = self::completes(self::$officer, $person);

		$corrected = self::after(self::$officer, 'POST', "/people/$rut/corrections", ['leaveType' => 'annualLeave', 'period' => self::$year, 'days' => 1, 'reason' => 'Error de digitación']);

		$movement = self::movements($person, 'kind', 'correction')[0]['id'];
		self::assertSame([[self::$officer, self::AUDIT_LINE . "Balance corrected by Movement $movement"]], $corrected);
		self::assertOneLine('Start date corrected', self::after(self::$officer, 'POST', "/people/$rut/start-date", ['startDate' => '2018-03-05', 'reason' => 'Decreto de nombramiento']));
		self::assertOneLine('Regime changed', self::after(self::$officer, 'POST', "/people/$rut/regimes", ['regime' => 'honorarios', 'from' => self::$year . '-02-01', 'reason' => 'Fin de contrato']));
	}

	public function testAJefaturaAStandInAndADelegationEachLeaveOneLine(): void {
		$jefatura = self::person();
		$jefaturaRut = self::completes(self::$officer, $jefatura);
		$rut = self::completes(self::$officer, self::person());
		$standIn = self::person();

		self::assertOneLine('Jefatura assigned', self::after(self::$officer, 'POST', "/people/$rut/jefatura", ['jefatura' => $jefatura]));
		$end = self::auditLogEnd();
		$named = self::names(self::$officer, $jefaturaRut, ['standIn' => $standIn, 'from' => self::march(1, 0), 'to' => self::march(1, 4)]);
		self::assertSame(201, $named['status'], json_encode($named['data']));
		self::assertSame([[self::$officer, self::AUDIT_LINE . 'Stand-in ' . $named['data']['person']['standIns'][0]['id'] . ' named']], self::audited($end));
		$recorded = self::after(self::$officer, 'POST', '/settings/delegation', ['number' => '4321', 'date' => self::$year . '-01-02']);
		self::assertCount(1, $recorded);
		self::assertMatchesRegularExpression('/^Recursos Humanos: Delegation \d+ recorded$/', $recorded[0][1]);
	}

	public function testEachSettingsChangeLeavesOneLine(): void {
		$admin = self::person();
		self::joins($admin, 'admin');
		$picked = array_column(self::ocs($admin, 'GET', self::APP . '/settings/overview-groups')['data']['groups'], 'id');
		self::assertSame([[$admin, self::AUDIT_LINE . 'Overview groups set']], self::after($admin, 'POST', '/settings/overview-groups', ['groups' => $picked]));

		$end = self::auditLogEnd();
		$type = self::adds(self::$officer, ['name' => 'Día de la comuna ' . bin2hex(random_bytes(3))])['data']['localLeaveType']['id'];
		self::assertSame([[self::$officer, self::AUDIT_LINE . "Local leave type $type added"]], self::audited($end));
		self::assertSame([[self::$officer, self::AUDIT_LINE . "Local leave type $type changed"]],
			self::after(self::$officer, 'POST', "/local-leave-types/$type/versions", ['perYear' => 2, 'from' => (self::$year + 1) . '-01-01']));
	}

	public function testAHolidayChangeLeavesOneLineAndItsRecountOnePerRequest(): void {
		$from = self::weekdayOf('november', 3, 0);
		$to = self::weekdayOf('november', 3, 4);
		$id = self::approvedAndRegistered(self::$officer, self::$director, self::staff(self::$officer), 'annualLeave', $from, $to);
		$end = self::auditLogEnd();

		$added = self::ocs(self::$officer, 'POST', self::APP . '/holidays', ['date' => self::freeDay(self::$officer, $from, $to), 'name' => 'Aniversario comunal', 'scope' => 'local']);

		self::assertSame(201, $added['status'], json_encode($added['data']));
		$holiday = $added['data']['holiday']['id'];
		self::assertSame([[self::$officer, self::AUDIT_LINE . "Request $id recounted"], [self::$officer, self::AUDIT_LINE . "Public holiday $holiday added"]], self::ours($id, self::audited($end)));
		self::assertSame([[self::$officer, self::AUDIT_LINE . "Request $id recounted"], [self::$officer, self::AUDIT_LINE . "Public holiday $holiday removed"]],
			self::ours($id, self::after(self::$officer, 'POST', "/holidays/$holiday/removal")));
	}

	/**
	 * A call to the app's API v1 as $viewer, which must succeed.
	 *
	 * @param array<string, mixed>|null $body
	 * @return list<array{string, string}> the audit-log lines it left, as audited() reads them
	 */
	private static function after(string $viewer, string $method, string $path, ?array $body = null): array {
		$end = self::auditLogEnd();
		$answer = self::ocs($viewer, $method, self::APP . $path, $body);
		self::assertLessThan(300, $answer['status'], "$path: " . json_encode($answer['data']));
		return self::audited($end);
	}

	/**
	 * @param list<array{string, string}> $lines
	 * @return list<array{string, string}> the lines but those of other Requests, which an earlier run may have left on the day
	 */
	private static function ours(int $id, array $lines): array {
		return array_values(array_filter($lines, static fn (array $line): bool => !str_starts_with($line[1], self::AUDIT_LINE . 'Request ') || $line[1] === self::AUDIT_LINE . "Request $id recounted"));
	}

	/** @param list<array{string, string}> $lines the HR officer's one line of $action on a person's record */
	private static function assertOneLine(string $action, array $lines): void {
		self::assertCount(1, $lines);
		self::assertSame(self::$officer, $lines[0][0]);
		self::assertMatchesRegularExpression(sprintf(self::RECORD, $action), $lines[0][1]);
	}
}
