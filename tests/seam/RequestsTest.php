<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The first end-to-end Request (recursos-humanos#6): a person asks for Annual leave or an
 * Administrative day; Available is the Balance minus the Requests in flight, and nothing goes
 * above it; the assigned Jefatura decides «por delegación del Director/a», the Director decides
 * for a person without one; a rejection carries its reason; each step is in the trail, and the
 * decider and the person are notified. HR registers an approved Request from «Por registrar»
 * (recursos-humanos#7): only then does the Balance move, by a «Uso» Movement, and a shift
 * person's days counted may change first, with a reason. An Administrative day is asked whole or
 * as a half day; a Request across 31 December takes each day from its own year; a split Annual
 * leave warns of the 10-day block; Accumulation is a Request too, and Annual leave uses the
 * accumulated period first (recursos-humanos#9). The days asked are in the first two weeks of
 * March of the current year, which hold no Public holiday in any year (Good Friday falls on 20
 * March at the earliest), or in February, which holds none either, or from 28 December to 8
 * January, whose only one is 1 January; so the suite reads the same any day it runs.
 */
class RequestsTest extends SeamTestCase {
	private const API = '/apps/recursos_humanos/api/v1';
	private const NOTIFICATIONS = '/apps/notifications/api/v2/notifications';

	private static string $officer;
	private static string $director;
	private static string $jefatura;
	private static int $year;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		self::$director = self::person();
		self::joins(self::$director, 'role-director-cesfam');
		self::$jefatura = self::person();
		self::$year = (int)(new DateTimeImmutable('now', new DateTimeZone('America/Santiago')))->format('Y');
		$recorded = self::ocs(self::$officer, 'POST', self::API . '/settings/delegation', ['number' => '1234', 'date' => self::$year . '-01-01']);
		self::assertSame(201, $recorded['status'], json_encode($recorded['data']));
	}

	public function testOnlyHrRecordsTheDelegationAndEveryoneReadsTheOneInForce(): void {
		$staff = self::person();

		self::assertSame(403, self::ocs($staff, 'POST', self::API . '/settings/delegation', ['number' => '99', 'date' => self::$year . '-01-02'])['status']);
		self::assertSame([422, ['message' => 'Escribe el número de la resolución.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . '/settings/delegation', ['number' => ' ', 'date' => self::$year . '-01-02'])));
		self::assertSame([422, ['message' => 'Elige la fecha de la resolución.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . '/settings/delegation', ['number' => '99', 'date' => 'ayer'])));

		$read = self::ocs($staff, 'GET', self::API . '/settings/delegation');
		self::assertSame(200, $read['status']);
		self::assertSame(['number' => '1234', 'date' => self::$year . '-01-01'], array_intersect_key($read['data']['delegation'], ['number' => 0, 'date' => 0]));
		self::assertSame(self::$officer, $read['data']['delegation']['recordedBy']['uid']);
	}

	public function testAPendingRequestLowersAvailableButNotTheBalance(): void {
		$person = self::completed(self::$jefatura);

		$asked = self::asks($person, 'annualLeave', self::march(1, 0), self::march(1, 4));

		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$request = $asked['data']['request'];
		self::assertSame(['pending', 5, 'habiles', [['year' => self::$year, 'days' => 5]]],
			[$request['state'], $request['days'], $request['unit'], $request['years']]);
		self::assertSame(['leaveType' => 'annualLeave', 'period' => self::$year, 'unit' => 'habiles', 'balance' => 15, 'granted' => 15, 'available' => 10],
			self::balance($person, 'annualLeave'), 'Available drops by the pending days; the Balance waits for registration');
	}

	public function testASecondRequestAboveAvailableIsRefusedWithThePerYearReasonWhichThePreviewAlreadyShows(): void {
		$person = self::completed(self::$jefatura);
		self::assertSame(201, self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 4))['status']);
		$reason = sprintf('%d: pides 2 días hábiles y tu disponible es 1: saldo 6 menos 5 en solicitudes en curso.', self::$year);

		$preview = self::ocs($person, 'GET', self::API . '/requests/preview?' . http_build_query(['from' => self::march(2, 0), 'to' => self::march(2, 1), 'leaveType' => 'administrativeDay']));

		self::assertSame(200, $preview['status'], 'a blocking error still shows the count');
		self::assertSame([2, [$reason], [['year' => self::$year, 'balance' => 6, 'inFlight' => 5, 'available' => 1, 'accumulated' => 0]]],
			[$preview['data']['days'], $preview['data']['errors'], $preview['data']['available']]);
		self::assertSame([422, ['message' => $reason]], self::answer(self::asks($person, 'administrativeDay', self::march(2, 0), self::march(2, 1))));
	}

	public function testTheUnitComesFromTheLeaveTypeAndAContradictingOneIsRefused(): void {
		$person = self::completed(self::$jefatura);
		$range = ['from' => self::march(1, 0), 'to' => self::march(1, 6)];

		$preview = self::ocs($person, 'GET', self::API . '/requests/preview?' . http_build_query($range + ['leaveType' => 'annualLeave']));

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([5, [], [['year' => self::$year, 'balance' => 15, 'inFlight' => 0, 'available' => 15, 'accumulated' => 0]]],
			[$preview['data']['days'], $preview['data']['errors'], $preview['data']['available']], 'Annual leave counts in días hábiles');
		self::assertSame([422, ['message' => 'Feriado legal: se cuenta en días hábiles.']],
			self::answer(self::ocs($person, 'GET', self::API . '/requests/preview?' . http_build_query($range + ['leaveType' => 'annualLeave', 'unit' => 'corridos']))));
	}

	public function testARequestOverlappingAnotherInFlightIsRefused(): void {
		$person = self::completed(self::$jefatura);
		self::assertSame(201, self::asks($person, 'annualLeave', self::march(1, 0), self::march(1, 4))['status']);

		$overlap = self::asks($person, 'administrativeDay', self::march(1, 2), self::march(1, 2));

		$first = (int)substr(self::march(1, 0), 8);
		self::assertSame([422, ['message' => sprintf('Ya tienes una solicitud en esas fechas: feriado legal, del %d al %d de marzo de %d.', $first, $first + 4, self::$year)]],
			self::answer($overlap));
	}

	public function testNobodyAsksBeforeHrCompletesTheirRecordNorAsksAnnualLeaveBeforeTheirFirstYear(): void {
		self::assertSame([422, ['message' => 'Recursos Humanos todavía no completa tu ficha: cuando lo haga, podrás pedir días.']],
			self::answer(self::asks(self::person(), 'administrativeDay', self::march(1, 0), self::march(1, 0))));

		$year = self::$year;
		$newcomer = self::completed(self::$jefatura, ['startDate' => "$year-01-01", 'regimeFrom' => "$year-01-01", 'priorMonths' => 0]);

		self::assertSame([422, ['message' => sprintf('Tendrás feriado legal desde el 2 de enero de %d, al cumplir más de un año de servicio.', $year + 1)]],
			self::answer(self::asks($newcomer, 'annualLeave', self::march(2, 0), self::march(2, 0))));
	}

	public function testTheJefaturaApprovesByDelegationAndNobodyElseDecides(): void {
		$person = self::completed(self::$jefatura);
		$id = self::asks($person, 'annualLeave', self::march(2, 0), self::march(2, 4))['data']['request']['id'];

		self::assertContains($id, array_column(self::ocs(self::$jefatura, 'GET', self::API . '/decisions')['data']['requests'], 'id'));
		self::assertSame(404, self::ocs(self::person(), 'POST', self::API . "/requests/$id/approval")['status'], 'a stranger does not even see it');
		self::assertSame(403, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/approval")['status'], 'HR registers, it does not decide');
		self::assertSame(403, self::ocs($person, 'POST', self::API . "/requests/$id/approval")['status'], 'nobody decides their own Request');

		$approved = self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/approval");

		self::assertSame(201, $approved['status'], json_encode($approved['data']));
		self::assertSame('approved', $approved['data']['request']['state']);
		self::assertSame([
			['kind' => 'asked', 'actor' => $person, 'capacity' => null, 'delegation' => null, 'note' => null],
			['kind' => 'approved', 'actor' => self::$jefatura, 'capacity' => 'delegation', 'delegation' => ['number' => '1234', 'date' => self::$year . '-01-01'], 'note' => null],
		], self::trail($approved['data']['request']));
		self::assertSame([422, ['message' => 'Esta solicitud ya está decidida.']], self::answer(self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/approval")));
		self::assertSame([15, 10], array_values(array_intersect_key(self::balance($person, 'annualLeave'), ['balance' => 0, 'available' => 0])),
			'approved but not registered: still in flight');
	}

	public function testARejectionNeedsAWrittenReasonWhichThePersonReadsWithTheEstablishmentRule(): void {
		$jefatura = self::person();
		$person = self::completed($jefatura);
		$id = self::asks($person, 'annualLeave', self::march(2, 0), self::march(2, 1))['data']['request']['id'];
		$reason = 'Ese lunes el vacunatorio queda sin enfermera. ¿Puedes pedir la semana siguiente?';

		self::assertSame([422, ['message' => 'Escribe el motivo del rechazo: la persona lo ve en su solicitud.']],
			self::answer(self::ocs($jefatura, 'POST', self::API . "/requests/$id/rejection", ['reason' => '  '])));
		self::assertSame(201, self::ocs($jefatura, 'POST', self::API . "/requests/$id/rejection", ['reason' => $reason])['status']);

		$request = self::ocs($person, 'GET', self::API . "/requests/$id")['data']['request'];
		self::assertSame('rejected', $request['state']);
		self::assertSame(['kind' => 'rejected', 'actor' => $jefatura, 'capacity' => 'delegation', 'delegation' => ['number' => '1234', 'date' => self::$year . '-01-01'], 'note' => $reason],
			self::trail($request)[1]);
		$rule = array_column($request['ruleVersions'], null, 'rule')['annualLeaveRejection'] ?? null;
		self::assertNotNull($rule, 'a rejected Annual leave cites the establishment rule that allows it');
		self::assertTrue($rule['establishmentRule']);
		self::assertSame(15, self::balance($person, 'annualLeave')['available'], 'a rejected Request is no longer in flight');
		$notice = self::notification($person, $id);
		self::assertSame("$jefatura rechazó tu solicitud", $notice['subject']);
		self::assertStringContainsString("«{$reason}»", $notice['message']);
	}

	public function testWithoutAJefaturaTheDirectorDecidesAsDirector(): void {
		$person = self::completed(null);
		$decider = self::ocs($person, 'GET', self::API . '/me')['data']['person']['decider'];
		self::assertSame('director', $decider['capacity']);
		self::assertContains(self::$director, array_column($decider['accounts'], 'uid'));
		$id = self::asks($person, 'administrativeDay', self::march(1, 3), self::march(1, 3))['data']['request']['id'];

		self::assertContains($id, array_column(self::ocs(self::$director, 'GET', self::API . '/decisions')['data']['requests'], 'id'));
		$approved = self::ocs(self::$director, 'POST', self::API . "/requests/$id/approval");

		self::assertSame(201, $approved['status'], json_encode($approved['data']));
		self::assertSame(['kind' => 'approved', 'actor' => self::$director, 'capacity' => 'director', 'delegation' => null, 'note' => null],
			self::trail($approved['data']['request'])[1]);
	}

	public function testPorDecidirListsTheRequestsOldestFirstWithAvailableBeforeTheirDays(): void {
		$jefatura = self::person();
		$first = self::completed($jefatura);
		$second = self::completed($jefatura);
		self::assertTrue(self::ocs($jefatura, 'GET', self::API . '/me')['data']['roles']['jefatura'], 'the menu shows «Por decidir»');
		$week = self::asks($first, 'annualLeave', self::march(1, 0), self::march(1, 4))['data']['request']['id'];
		$other = self::asks($second, 'administrativeDay', self::march(1, 0), self::march(1, 0))['data']['request']['id'];
		$twoDays = self::asks($first, 'annualLeave', self::march(2, 0), self::march(2, 1))['data']['request']['id'];

		$queue = self::ocs($jefatura, 'GET', self::API . '/decisions')['data'];

		self::assertSame([$week, $other, $twoDays], array_column($queue['requests'], 'id'));
		$byId = array_column($queue['requests'], null, 'id');
		$year = self::$year;
		self::assertSame([['year' => $year, 'balance' => 15, 'inFlight' => 2, 'available' => 13, 'accumulated' => 0]], $byId[$week]['available'],
			'Available before this Request counts the others in flight, and its own days come off it');
		self::assertSame([['year' => $year, 'balance' => 15, 'inFlight' => 5, 'available' => 10, 'accumulated' => 0]], $byId[$twoDays]['available']);
		self::assertSame([['year' => $year, 'days' => 2]], $byId[$twoDays]['years']);
		self::assertSame(['number' => '1234', 'date' => "$year-01-01"], array_intersect_key($queue['delegation'], ['number' => 0, 'date' => 0]));
	}

	public function testTheDeciderIsNotifiedOfTheAskAndThePersonOfTheApproval(): void {
		$jefatura = self::person();
		$person = self::completed($jefatura);
		$id = self::asks($person, 'annualLeave', self::march(2, 2), self::march(2, 4))['data']['request']['id'];

		$asked = self::notification($jefatura, $id);
		self::assertSame("$person pide feriado legal", $asked['subject']);
		self::assertStringContainsString('3 días hábiles', $asked['message']);

		self::ocs($jefatura, 'POST', self::API . "/requests/$id/approval");

		$approved = self::notification($person, $id);
		self::assertSame("$jefatura aprobó tu solicitud", $approved['subject']);
		self::assertStringContainsString('por delegación del Director/a', $approved['message']);
		self::assertNull(self::notification($jefatura, $id), 'the decided ask leaves the decider\'s notifications');
	}

	public function testOnlyThePersonTheirDeciderAndHrReadARequestWithTheRuleVersionsItWasCountedWith(): void {
		$person = self::completed(self::$jefatura);
		$leave = self::asks($person, 'annualLeave', self::march(1, 0), self::march(1, 0))['data']['request']['id'];
		$day = self::asks($person, 'administrativeDay', self::march(2, 0), self::march(2, 0))['data']['request']['id'];

		foreach ([$person, self::$jefatura, self::$officer] as $reader) {
			self::assertSame(200, self::ocs($reader, 'GET', self::API . "/requests/$leave")['status']);
		}
		self::assertSame(404, self::ocs(self::person(), 'GET', self::API . "/requests/$leave")['status']);

		$mine = self::ocs($person, 'GET', self::API . '/requests')['data']['requests'];
		self::assertSame([$day, $leave], array_column($mine, 'id'), 'the person\'s own Requests, newest first');
		$cited = static fn (array $request): array => array_map(static fn (array $rule): string => "{$rule['rule']} v{$rule['version']}", $request['ruleVersions']);
		self::assertSame(['annualLeaveDays v1', 'annualLeaveEligibility v1', 'annualLeaveBlock v1'], $cited($mine[1]));
		self::assertSame(['administrativeDays v1'], $cited($mine[0]));
		self::assertSame('Ley 19.378 art. 17', $mine[0]['ruleVersions'][0]['basis']);
	}

	public function testHrRegistersAnApprovedRequestFromPorRegistrarAndOnlyThenTheBalanceMoves(): void {
		$person = self::completed(self::$jefatura);
		$first = self::approved($person, 'annualLeave', self::march(1, 0), self::march(1, 4));
		$second = self::approved($person, 'administrativeDay', self::march(2, 0), self::march(2, 0));

		foreach ([$person, self::$jefatura] as $other) {
			self::assertSame([403, ['message' => 'Solo Recursos Humanos registra las solicitudes.']],
				self::answer(self::ocs($other, 'GET', self::API . '/registrations')));
			self::assertSame(403, self::ocs($other, 'POST', self::API . "/requests/$first/registration")['status']);
		}
		$queue = array_column(self::ocs(self::$officer, 'GET', self::API . '/registrations')['data']['requests'], 'id');
		self::assertSame([$first, $second], array_values(array_intersect($queue, [$first, $second])), '«Por registrar»: the approved Requests, oldest first');
		self::assertSame([15, 10], array_values(array_intersect_key(self::balance($person, 'annualLeave'), ['balance' => 0, 'available' => 0])));

		$registered = self::ocs(self::$officer, 'POST', self::API . "/requests/$first/registration");

		self::assertSame(201, $registered['status'], json_encode($registered['data']));
		$request = $registered['data']['request'];
		self::assertSame('registered', $request['state']);
		self::assertIsInt($request['folio']);
		self::assertSame(['kind' => 'registered', 'actor' => self::$officer, 'capacity' => null, 'delegation' => null, 'note' => null], self::trail($request)[2]);
		self::assertSame(['leaveType' => 'annualLeave', 'period' => self::$year, 'unit' => 'habiles', 'balance' => 10, 'granted' => 15, 'available' => 10],
			self::balance($person, 'annualLeave'), 'registration moves the Balance by the days Available had already set aside');
		self::assertSame([['leaveType' => 'annualLeave', 'period' => self::$year, 'date' => self::march(1, 0), 'quantity' => -5, 'request' => $first]],
			array_map(static fn (array $movement): array => array_intersect_key($movement, ['leaveType' => 0, 'period' => 0, 'date' => 0, 'quantity' => 0, 'request' => 0]),
				self::movements($person, 'use')), 'one «Uso» Movement for the one year the Request touches');
		self::assertNotContains($first, array_column(self::ocs(self::$officer, 'GET', self::API . '/registrations')['data']['requests'], 'id'));
		self::assertSame([422, ['message' => 'Esta solicitud ya está registrada.']], self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$first/registration")));
		$notice = self::notification($person, $first);
		self::assertSame(self::$officer . ' registró tu solicitud', $notice['subject']);
		self::assertStringContainsString("folio {$request['folio']}", $notice['message']);

		$next = self::ocs(self::$officer, 'POST', self::API . "/requests/$second/registration")['data']['request'];
		self::assertGreaterThan($request['folio'], $next['folio'], 'each registration takes the next folio');
	}

	public function testOnlyAnApprovedRequestIsRegistered(): void {
		$person = self::completed(self::$jefatura);
		$pending = self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 0))['data']['request']['id'];
		$rejected = self::asks($person, 'administrativeDay', self::march(1, 1), self::march(1, 1))['data']['request']['id'];
		self::assertSame(201, self::ocs(self::$jefatura, 'POST', self::API . "/requests/$rejected/rejection", ['reason' => 'Ese día hay campaña.'])['status']);

		foreach ([$pending, $rejected] as $id) {
			self::assertSame([422, ['message' => 'Solo se registra una solicitud aprobada.']],
				self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")));
		}
		self::assertSame(404, self::ocs(self::$officer, 'POST', self::API . '/requests/2147483000/registration')['status']);
		self::assertSame(6, self::balance($person, 'administrativeDay')['balance']);
	}

	public function testHrChangesTheDaysCountedForShiftStaffWithAReasonAndTheTrailKeepsTheAppsCount(): void {
		$person = self::completed(self::$jefatura, ['shift' => true]);
		$id = self::approved($person, 'administrativeDay', self::march(1, 0), self::march(1, 6));
		$adjusts = static fn (array $body, ?string $who = null): array => self::answer(self::ocs($who ?? self::$officer, 'POST', self::API . "/requests/$id/adjustment", $body));
		$reason = 'Turno 4x4: en esa semana tiene cuatro días de turno.';

		self::assertSame(403, $adjusts(['days' => 4, 'reason' => $reason], self::$jefatura)[0]);
		self::assertSame([422, ['message' => 'Escribe el motivo del ajuste: queda en el recorrido de la solicitud.']], $adjusts(['days' => 4, 'reason' => ' ']));
		self::assertSame([422, ['message' => 'El motivo va en a lo más 1000 caracteres.']], $adjusts(['days' => 4, 'reason' => str_repeat('a', 1001)]));
		foreach ([0, 4.25, 7.5] as $days) {
			self::assertSame([422, ['message' => 'Los días van de 0,5 a 7, en días enteros o medios días.']], $adjusts(['days' => $days, 'reason' => $reason]), "$days days");
		}
		self::assertSame([422, ['message' => sprintf('%d: 6,5 días hábiles son más que el disponible de la persona: 6.', self::$year)]],
			$adjusts(['days' => 6.5, 'reason' => $reason]));

		[$status, $data] = $adjusts(['days' => 4, 'reason' => $reason]);

		self::assertSame(201, $status, json_encode($data));
		self::assertSame([5, 4], [$data['request']['days'], $data['request']['adjustedDays']], 'the app\'s count stays beside HR\'s');
		$step = $data['request']['trail'][2];
		self::assertSame(['adjusted', self::$officer, 4, $reason], [$step['kind'], $step['actor']['uid'], $step['days'], $step['note']]);
		$rule = array_column($data['request']['ruleVersions'], null, 'rule')['shiftStaffCount'] ?? null;
		self::assertNotNull($rule, 'the adjusted Request cites the establishment rule for shift staff');
		self::assertTrue($rule['establishmentRule']);
		self::assertSame(2, self::balance($person, 'administrativeDay')['available'], 'Available sets aside the adjusted days');

		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status']);
		self::assertSame([-4], array_column(self::movements($person, 'use'), 'quantity'), 'registration uses the adjusted days');
		self::assertSame([422, ['message' => 'Esta solicitud ya está registrada.']], $adjusts(['days' => 3, 'reason' => $reason]));
	}

	public function testOnlyAnApprovedRequestOfShiftStaffHasItsDaysChanged(): void {
		$regular = self::completed(self::$jefatura);
		$approved = self::approved($regular, 'administrativeDay', self::march(1, 0), self::march(1, 1));
		$shift = self::completed(self::$jefatura, ['shift' => true]);
		$pending = self::asks($shift, 'administrativeDay', self::march(1, 0), self::march(1, 1))['data']['request']['id'];
		$body = ['days' => 1, 'reason' => 'Turno de noche.'];

		self::assertSame([422, ['message' => 'Solo se ajustan los días del personal de turno: esta persona no lo es en su ficha.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$approved/adjustment", $body)));
		self::assertSame([422, ['message' => 'Solo se ajustan los días de una solicitud aprobada.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$pending/adjustment", $body)));
		self::assertSame(404, self::ocs(self::$officer, 'POST', self::API . '/requests/2147483000/adjustment', $body)['status']);
	}

	public function testAHalfAdministrativeDayCountsHalfADayAndIsRefusedOnAWeekendOrAPublicHoliday(): void {
		$person = self::completed(self::$jefatura);
		$monday = self::march(1, 0);

		$preview = self::previews($person, ['from' => $monday, 'to' => $monday, 'leaveType' => 'administrativeDay', 'half' => 'morning']);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([0.5, [['year' => self::$year, 'days' => 0.5]], []], [$preview['data']['days'], $preview['data']['years'], $preview['data']['errors']]);
		$asked = self::asks($person, 'administrativeDay', $monday, $monday, 'morning');
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		self::assertSame(['morning', 0.5], [$asked['data']['request']['half'], $asked['data']['request']['days']]);
		self::assertSame(5.5, self::balance($person, 'administrativeDay')['available']);
		$id = $asked['data']['request']['id'];
		self::assertSame(201, self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/approval")['status']);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status']);
		self::assertSame([-0.5], array_column(self::movements($person, 'use'), 'quantity'), 'registration takes half a day off the Balance');

		$noDays = [422, ['message' => 'En esas fechas no hay días hábiles: son fines de semana o días feriados.']];
		self::assertSame($noDays, self::answer(self::asks($person, 'administrativeDay', self::march(1, 5), self::march(1, 5), 'afternoon')), 'a Saturday');
		self::assertSame($noDays, self::answer(self::asks($person, 'administrativeDay', self::$year . '-01-01', self::$year . '-01-01', 'morning')), 'Año Nuevo');
	}

	public function testAHalfDayIsOneDayOfALeaveTypeTakenInHalvesInTheMorningOrTheAfternoon(): void {
		$person = self::completed(self::$jefatura);
		$day = self::march(2, 1);
		$refused = static fn (array $query): array => self::answer(self::previews($person, ['from' => $day, 'to' => $day] + $query));

		self::assertSame([422, ['message' => 'Feriado legal: se pide por días enteros.']], $refused(['leaveType' => 'annualLeave', 'half' => 'morning']));
		self::assertSame([422, ['message' => 'Elige mañana o tarde para el medio día.']], $refused(['leaveType' => 'administrativeDay', 'half' => 'noon']));
		self::assertSame([422, ['message' => 'Elige el tipo de permiso: feriado legal o días administrativos.']], $refused(['unit' => 'habiles', 'half' => 'morning']));
		self::assertSame([422, ['message' => 'Un medio día empieza y termina el mismo día.']],
			self::answer(self::asks($person, 'administrativeDay', $day, self::march(2, 2), 'afternoon')));
		self::assertSame([422, ['message' => 'Feriado legal: se pide por días enteros.']], self::answer(self::asks($person, 'annualLeave', $day, $day, 'afternoon')));
		self::assertSame([422, ['message' => 'Elige mañana o tarde para el medio día.']], self::answer(self::asks($person, 'administrativeDay', $day, $day, 'noon')));
		self::assertSame([], self::ocs($person, 'GET', self::API . '/requests')['data']['requests'], 'nothing refused was saved');
	}

	public function testARequestAcross31DecemberTakesEachDayFromItsOwnYearAndRegistersOneUseMovementPerYear(): void {
		$person = self::completed(self::$jefatura);
		$year = self::$year;
		$next = $year + 1;
		[$from, $to] = ["$year-12-28", "$next-01-08"];
		[$inYear, $inNext] = [self::weekdaysBut1January($from, "$year-12-31"), self::weekdaysBut1January("$next-01-01", $to)];

		$preview = self::previews($person, ['from' => $from, 'to' => $to, 'leaveType' => 'annualLeave']);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([['year' => $year, 'days' => $inYear], ['year' => $next, 'days' => $inNext]], $preview['data']['years']);
		self::assertSame([
			['year' => $year, 'balance' => 15, 'inFlight' => 0, 'available' => 15, 'accumulated' => 0],
			['year' => $next, 'balance' => 15, 'inFlight' => 0, 'available' => 15, 'accumulated' => 0],
		], $preview['data']['available'], 'next year\'s Balance is what the Year close will grant');
		self::assertSame([], $preview['data']['errors']);

		$id = self::approved($person, 'annualLeave', $from, $to);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status']);

		self::assertSame([
			['period' => $next, 'date' => "$next-01-01", 'quantity' => -$inNext, 'request' => $id],
			['period' => $year, 'date' => $from, 'quantity' => -$inYear, 'request' => $id],
		], array_map(static fn (array $movement): array => array_intersect_key($movement, ['period' => 0, 'date' => 0, 'quantity' => 0, 'request' => 0]),
			self::movements($person, 'use')), 'one «Uso» Movement per year, each in its own period');
	}

	public function testTheDaysOfARequestAcross31DecemberAreNotAdjusted(): void {
		$year = self::$year;
		$person = self::completed(self::$jefatura, ['shift' => true]);
		$id = self::approved($person, 'administrativeDay', "$year-12-30", ($year + 1) . '-01-04');

		self::assertSame([422, ['message' => 'Solo se ajustan los días de una solicitud dentro de un mismo año.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$id/adjustment", ['days' => 2, 'reason' => 'Turno de noche.'])));
	}

	public function testTheTenDayBlockWarningShowsInThePreviewAndOnTheRequestAndNeverRefuses(): void {
		$person = self::completed(self::$jefatura);
		$range = ['from' => self::march(1, 0), 'to' => self::march(2, 0)];
		$warning = sprintf('%d: tras esta solicitud quedan 9 días hábiles de feriado legal, y ninguna parte del año es de al menos 10 días hábiles, como pide la ley.', self::$year);

		$preview = self::previews($person, $range + ['leaveType' => 'annualLeave']);

		self::assertSame([6, [$warning], []], [$preview['data']['days'], $preview['data']['warnings'], $preview['data']['errors']]);
		$asked = self::asks($person, 'annualLeave', $range['from'], $range['to']);
		self::assertSame(201, $asked['status'], 'a warning never refuses the send');
		self::assertSame([$warning], $asked['data']['request']['warnings']);
		$queue = array_column(self::ocs(self::$jefatura, 'GET', self::API . '/decisions')['data']['requests'], null, 'id');
		self::assertSame([$warning], $queue[$asked['data']['request']['id']]['warnings'], 'the Jefatura approves knowingly');
	}

	public function testNoTenDayBlockWarningWhileTheYearStillHoldsABlockOrAlreadyHasOne(): void {
		$person = self::completed(self::$jefatura);

		self::assertSame([], self::previews($person, ['from' => self::march(1, 0), 'to' => self::march(1, 4), 'leaveType' => 'annualLeave'])['data']['warnings'],
			'five days leave ten');
		self::assertSame([], self::asks($person, 'annualLeave', self::march(1, 0), self::march(2, 4))['data']['request']['warnings'], 'the block itself');
		self::assertSame([], self::previews($person, ['from' => self::monday('february', 1, 0), 'to' => self::monday('february', 1, 1), 'leaveType' => 'annualLeave'])['data']['warnings'],
			'the year already has its block in flight');
	}

	public function testAnAccumulationIsAskedDecidedAndRegisteredLikeAnyRequestAndTakesNoDays(): void {
		$person = self::completed(self::$jefatura);
		$year = self::$year;
		self::assertSame(201, self::asks($person, 'annualLeave', self::march(1, 0), self::march(1, 1))['status']);

		$preview = self::ocs($person, 'GET', self::API . '/requests/accumulation/preview');

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame(['year' => $year, 'days' => 13, 'errors' => [], 'warnings' => []], $preview['data'], 'this year\'s Annual leave left after the Requests in flight');
		$asked = self::ocs($person, 'POST', self::API . '/requests/accumulation', ['comment' => 'Quiero juntarlo con el del próximo año.']);
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$request = $asked['data']['request'];
		self::assertSame(['accumulation', 'annualLeave', 'pending', 13, "$year-12-31", []], [$request['kind'], $request['leaveType'], $request['state'], $request['days'], $request['to'], $request['available']]);
		self::assertSame(['annualLeaveAccumulation'], array_column($request['ruleVersions'], 'rule'));
		self::assertSame([422, ['message' => "Ya pediste acumular tu feriado legal $year."]], self::answer(self::ocs($person, 'POST', self::API . '/requests/accumulation', ['comment' => ''])));
		self::assertSame(["Ya pediste acumular tu feriado legal $year."], self::ocs($person, 'GET', self::API . '/requests/accumulation/preview')['data']['errors']);
		self::assertSame(13, self::balance($person, 'annualLeave')['available'], 'an Accumulation sets no days aside');
		self::assertSame("$person pide acumular su feriado legal $year", self::notification(self::$jefatura, $request['id'])['subject']);

		self::assertSame(201, self::ocs(self::$jefatura, 'POST', self::API . "/requests/{$request['id']}/approval")['status']);
		self::assertSame([422, ['message' => 'Una acumulación no cuenta días: sus días no se ajustan.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/{$request['id']}/adjustment", ['days' => 2, 'reason' => 'Turno.'])));
		$registered = self::ocs(self::$officer, 'POST', self::API . "/requests/{$request['id']}/registration");

		self::assertSame(201, $registered['status'], json_encode($registered['data']));
		self::assertSame('registered', $registered['data']['request']['state']);
		self::assertIsInt($registered['data']['request']['folio']);
		self::assertSame([], self::movements($person, 'use'), 'registering it writes no Movement');
		self::assertSame(15, self::balance($person, 'annualLeave')['balance']);
		self::assertStringContainsString("Al cierre del año, tu feriado legal $year sin usar pasa a " . ($year + 1), self::notification($person, $request['id'])['message']);
	}

	public function testOnlyAPersonWithAnnualLeaveLeftAsksForAnAccumulation(): void {
		$year = self::$year;
		$asks = static fn (string $person): array => self::answer(self::ocs($person, 'POST', self::API . '/requests/accumulation', ['comment' => '']));
		self::assertSame([422, ['message' => 'Recursos Humanos todavía no completa tu ficha: cuando lo haga, podrás pedir días.']], $asks(self::person()));
		self::assertSame([422, ['message' => 'Estás a honorarios: sin feriado legal ni días administrativos.']],
			$asks(self::completed(self::$jefatura, ['regime' => 'honorarios'])));
		self::assertSame([422, ['message' => sprintf('Tendrás feriado legal desde el 2 de enero de %d, al cumplir más de un año de servicio.', $year + 1)]],
			$asks(self::completed(self::$jefatura, ['startDate' => "$year-01-01", 'regimeFrom' => "$year-01-01", 'priorMonths' => 0])));
		self::assertSame([422, ['message' => "Recursos Humanos aún no fija tus días administrativos de $year: ingresaste a mitad de año."]],
			$asks(self::completed(self::$jefatura, ['startDate' => "$year-03-02", 'regimeFrom' => "$year-03-02", 'priorMonths' => 0])));
		$person = self::completed(self::$jefatura);
		self::assertSame(201, self::asks($person, 'annualLeave', self::monday('february', 1, 0), self::monday('february', 3, 4))['status'], 'all 15 days in flight');

		self::assertSame([422, ['message' => "No te queda feriado legal $year sin usar para acumular."]], $asks($person));
		self::assertSame([422, ['message' => 'El comentario va en a lo más 1000 caracteres.']],
			self::answer(self::ocs(self::completed(self::$jefatura), 'POST', self::API . '/requests/accumulation', ['comment' => str_repeat('a', 1001)])));
	}

	public function testAnAccumulationThatWouldKeepThreePeriodsWarnsThatTheOldestLapses(): void {
		$person = self::completed(self::$jefatura);
		$year = self::$year;
		self::occ('recursos_humanos:grants', '--date=' . ($year - 1) . '-12-31');
		$warning = sprintf('Ya tienes acumulado el feriado legal %d: si acumulas el de %d, al cierre del año caduca el de %d, porque nunca se guardan más de 2 períodos.', $year - 1, $year, $year - 1);

		self::assertSame([$warning], self::ocs($person, 'GET', self::API . '/requests/accumulation/preview')['data']['warnings']);
		$asked = self::ocs($person, 'POST', self::API . '/requests/accumulation', ['comment' => '']);

		self::assertSame(201, $asked['status'], 'a warning never refuses the send');
		self::assertSame([$warning], $asked['data']['request']['warnings']);
	}

	public function testAnnualLeaveUsesTheAccumulatedPeriodFirst(): void {
		$person = self::completed(self::$jefatura);
		$year = self::$year;
		self::occ('recursos_humanos:grants', '--date=' . ($year - 1) . '-12-31');
		self::assertSame([[$year - 1, 15, 15], [$year, 15, 15]], self::periods($person, 'annualLeave'), 'the accumulated period is shown apart');
		[$from, $to] = [self::monday('february', 1, 0), self::monday('february', 4, 4)];

		$preview = self::previews($person, ['from' => $from, 'to' => $to, 'leaveType' => 'annualLeave']);

		self::assertSame([20, [['year' => $year, 'balance' => 30, 'inFlight' => 0, 'available' => 30, 'accumulated' => 15]], []],
			[$preview['data']['days'], $preview['data']['available'], $preview['data']['errors']]);
		$id = self::approved($person, 'annualLeave', $from, $to);
		self::assertSame([[$year - 1, 15, 0], [$year, 15, 10]], self::periods($person, 'annualLeave'), 'the days in flight come off the accumulated period first');
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status']);

		self::assertSame([[$year, -5], [$year - 1, -15]], array_map(static fn (array $movement): array => [$movement['period'], $movement['quantity']], self::movements($person, 'use')));
		self::assertSame([[$year, 10, 10]], self::periods($person, 'annualLeave'), 'a spent accumulated period is no longer open');
	}

	/**
	 * A complete record under the Estatuto APS with more than a year of service, so this year's
	 * Annual leave (15) and Administrative days (6) are granted; $jefatura decides its Requests.
	 *
	 * @param array<string, mixed> $change
	 */
	private static function completed(?string $jefatura, array $change = []): string {
		$uid = self::person();
		$answer = self::ocs(self::$officer, 'POST', self::API . '/people', self::record($uid, ['jefatura' => $jefatura] + $change));
		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		return $uid;
	}

	/** @return array{status: int, data: mixed} */
	private static function asks(string $person, string $leaveType, string $from, string $to, ?string $half = null): array {
		return self::ocs($person, 'POST', self::API . '/requests', ['leaveType' => $leaveType, 'from' => $from, 'to' => $to] + ($half === null ? [] : ['half' => $half]));
	}

	/**
	 * @param array<string, string> $query
	 * @return array{status: int, data: mixed} the count «Nueva solicitud» shows the person
	 */
	private static function previews(string $person, array $query): array {
		return self::ocs($person, 'GET', self::API . '/requests/preview?' . http_build_query($query));
	}

	/** A Request the person asks and self::$jefatura, their Jefatura, approves; its id. */
	private static function approved(string $person, string $leaveType, string $from, string $to): int {
		$id = self::asks($person, $leaveType, $from, $to)['data']['request']['id'];
		self::assertSame(201, self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/approval")['status']);
		return $id;
	}

	/** @return list<array<string, mixed>> the person's Movements of one kind, newest first, as «Mis días» reads them */
	private static function movements(string $person, string $kind): array {
		return array_values(array_filter(self::ocs($person, 'GET', self::API . '/me')['data']['person']['movements'],
			static fn (array $movement): bool => $movement['kind'] === $kind));
	}

	/** A day of March this year: $week 1 or 2 from its first Monday, $offset days after that Monday. */
	private static function march(int $week, int $offset): string {
		return self::monday('march', $week, $offset);
	}

	/** A day of $month this year: $week from its first Monday, $offset days after that Monday. */
	private static function monday(string $month, int $week, int $offset): string {
		return (new DateTimeImmutable(sprintf('first monday of %s %d', $month, self::$year), new DateTimeZone('UTC')))
			->modify(sprintf('+%d day', ($week - 1) * 7 + $offset))->format('Y-m-d');
	}

	/** The days Monday to Friday from $from to $to, both counted, but 1 January, Año Nuevo in every year. */
	private static function weekdaysBut1January(string $from, string $to): int {
		$days = 0;
		for ($day = new DateTimeImmutable($from); $day->format('Y-m-d') <= $to; $day = $day->modify('+1 day')) {
			$days += (int)$day->format('N') <= 5 && $day->format('m-d') !== '01-01' ? 1 : 0;
		}
		return $days;
	}

	/**
	 * @return list<array{int, float, float}> the person's open periods of a Leave type, oldest
	 *                                        first, each as [period, Balance, Available]
	 */
	private static function periods(string $person, string $type): array {
		$periods = array_filter(self::ocs($person, 'GET', self::API . '/me')['data']['person']['days']['periods'],
			static fn (array $balance): bool => $balance['leaveType'] === $type);
		return array_values(array_map(static fn (array $balance): array => [$balance['period'], $balance['balance'], $balance['available']], $periods));
	}

	/** @return array<string, mixed> this year's Balance of a Leave type, as the person's «Mis días» reads it */
	private static function balance(string $person, string $type): array {
		return array_column(self::ocs($person, 'GET', self::API . '/me')['data']['person']['days']['balances'], null, 'leaveType')[$type];
	}

	/**
	 * @param array<string, mixed> $request
	 * @return list<array<string, mixed>> its trail, each step without its time and the actor as a uid
	 */
	private static function trail(array $request): array {
		return array_map(static fn (array $step): array => [
			'kind' => $step['kind'],
			'actor' => $step['actor']['uid'],
			'capacity' => $step['capacity'],
			'delegation' => $step['delegation'] === null ? null : array_intersect_key($step['delegation'], ['number' => 0, 'date' => 0]),
			'note' => $step['note'],
		], $request['trail']);
	}

	/** @return array<string, mixed>|null the person's notification from this app about the Request, newest */
	private static function notification(string $person, int $request): ?array {
		foreach (self::ocs($person, 'GET', self::NOTIFICATIONS)['data'] ?? [] as $notification) {
			if ($notification['app'] === 'recursos_humanos' && $notification['object_type'] === 'request' && $notification['object_id'] === (string)$request) {
				return $notification;
			}
		}
		return null;
	}

	/**
	 * @param array{status: int, data: mixed} $answer
	 * @return array{int, mixed}
	 */
	private static function answer(array $answer): array {
		return [$answer['status'], $answer['data']];
	}
}
