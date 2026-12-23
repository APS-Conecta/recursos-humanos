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
 * person's days counted may change first, with a reason. The person Withdraws a pending Request
 * and asks for the Cancellation of an approved one before it starts, which the decider confirms
 * or not and HR registers (recursos-humanos#8). The other Legal leave types count by their Rule
 * versions: Training off its Balance, unpaid leave up to its days a year, and marriage or civil
 * union, bereavement by relationship and birth from their first day to the last the app finds;
 * an HR officer or the person's Jefatura enters a Request on the person's behalf, and a Request
 * for days already past is marked «Ingresada después» (recursos-humanos#10). A person on honorarios informs an Absence
 * notice, which their Jefatura acknowledges, and HR records a Sick leave by its dates alone, which gives no day of a
 * Registered Annual leave back and reads «Ausente» to everyone but its person and HR (recursos-humanos#12). An
 * Administrative day is asked whole or as a half day; a Request across 31 December takes each day from its own year;
 * a split Annual leave warns of the 10-day block; an Accumulation is a Request too (recursos-humanos#9). The days
 * asked are in the first two weeks of March, which hold no Public holiday in any year (Good Friday falls on 20 March
 * at the earliest): of the current year, or of next year for a Request that must not have started; or in February,
 * which holds none either, or from 28 December to 8 January, whose only one is 1 January; so the suite reads the
 * same any day it runs.
 */
class RequestsTest extends SeamTestCase {
	private const API = '/apps/recursos_humanos/api/v1';

	private static string $officer;
	/** The HR officer who records the class's Delegation. */
	private static string $recorder;
	private static string $director;
	private static string $jefatura;
	private static int $year;

	public static function setUpBeforeClass(): void {
		self::$recorder = self::person();
		self::joins(self::$recorder, 'role-recursos-humanos');
		self::$director = self::person();
		self::joins(self::$director, 'role-director-cesfam');
		self::$jefatura = self::person();
		self::$year = self::thisYear();
		$recorded = self::ocs(self::$recorder, 'POST', self::API . '/settings/delegation', ['number' => '1234', 'date' => self::$year . '-01-01']);
		self::assertSame(201, $recorded['status'], json_encode($recorded['data']));
	}

	protected function setUp(): void {
		// Each test's own HR officer: the class completes more records than one account may send
		// a minute (WRITE_LIMIT in ApiController).
		self::$officer = $this->inCargo('role-recursos-humanos');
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
		self::assertSame(self::$recorder, $read['data']['delegation']['recordedBy']['uid']);
	}

	public function testAPendingRequestLowersAvailableButNotTheBalance(): void {
		$person = self::completed(self::$jefatura);

		$asked = self::asks($person, 'annualLeave', self::march(1, 0), self::march(1, 4));

		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$request = $asked['data']['request'];
		self::assertSame(['pending', 5, 'habiles', [['year' => self::$year, 'days' => 5]]],
			[$request['state'], $request['days'], $request['unit'], $request['years']]);
		self::assertSame(['leaveType' => 'annualLeave', 'leaveTypeTitle' => 'Feriado legal', 'measure' => 'days', 'period' => self::$year, 'unit' => 'habiles', 'halves' => false, 'balance' => 15, 'granted' => 15, 'available' => 10],
			self::balance($person, 'annualLeave'), 'Available drops by the pending days; the Balance waits for registration');
	}

	public function testASecondRequestAboveAvailableIsRefusedWithThePerYearReasonWhichThePreviewAlreadyShows(): void {
		$person = self::completed(self::$jefatura);
		self::assertSame(201, self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 4))['status']);
		$reason = sprintf('%d: pides 2 días hábiles y tu disponible es 1: saldo 6 menos 5 en solicitudes en curso.', self::$year);

		$preview = self::previews($person, ['from' => self::march(2, 0), 'to' => self::march(2, 1), 'leaveType' => 'administrativeDay']);

		self::assertSame(200, $preview['status'], 'a blocking error still shows the count');
		self::assertSame([2, [$reason], [['year' => self::$year, 'balance' => 6, 'inFlight' => 5, 'available' => 1]]],
			[$preview['data']['days'], $preview['data']['errors'], $preview['data']['available']]);
		self::assertSame([422, ['message' => $reason]], self::answer(self::asks($person, 'administrativeDay', self::march(2, 0), self::march(2, 1))));
	}

	public function testARequestAboveAvailableAfterABalanceCorrectionIsNotApproved(): void {
		$person = self::completed(self::$jefatura);
		$id = self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 3))['data']['request']['id'];
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/people/$person/corrections",
			['leaveType' => 'administrativeDay', 'period' => self::$year, 'days' => -3, 'reason' => 'Tres días tomados antes de la app.'])['status']);

		$approved = self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/approval");

		self::assertSame([422, ['message' => sprintf('Pide más de lo disponible en %d.', self::$year)]], self::answer($approved));
		$card = array_column(self::ocs(self::$jefatura, 'GET', self::API . '/decisions')['data']['requests'], null, 'id')[$id];
		self::assertSame(['pending', [['year' => self::$year, 'balance' => 3, 'inFlight' => 0, 'available' => 3]]], [$card['state'], $card['available']],
			'«Por decidir» shows Available below the asked days');
		self::assertSame(201, self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/rejection", ['reason' => 'Sin días disponibles.'])['status'], 'it can still be rejected');
	}

	public function testTheUnitComesFromTheLeaveTypeAndAContradictingOneIsRefused(): void {
		$person = self::completed(self::$jefatura);
		$range = ['from' => self::march(1, 0), 'to' => self::march(1, 6)];

		$preview = self::previews($person, $range + ['leaveType' => 'annualLeave']);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([5, [], [['year' => self::$year, 'balance' => 15, 'inFlight' => 0, 'available' => 15]]],
			[$preview['data']['days'], $preview['data']['errors'], $preview['data']['available']], 'Annual leave counts in días hábiles');
		self::assertSame([422, ['message' => 'Feriado legal: se cuenta en días hábiles.']],
			self::answer(self::previews($person, $range + ['leaveType' => 'annualLeave', 'unit' => 'corridos'])));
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

		self::assertContains($id, self::toDecide(self::$jefatura));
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
		[$capacity, $accounts] = self::decider($person);
		self::assertSame('director', $capacity);
		self::assertContains(self::$director, $accounts);
		$id = self::asks($person, 'administrativeDay', self::march(1, 3), self::march(1, 3))['data']['request']['id'];

		self::assertContains($id, self::toDecide(self::$director));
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
		self::assertSame([['year' => $year, 'balance' => 15, 'inFlight' => 2, 'available' => 13]], $byId[$week]['available'],
			'Available before this Request counts the others in flight, and its own days come off it');
		self::assertSame([['year' => $year, 'balance' => 15, 'inFlight' => 5, 'available' => 10]], $byId[$twoDays]['available']);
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

		$mine = self::mine($person);
		self::assertSame([$day, $leave], array_column($mine, 'id'), 'the person\'s own Requests, newest first');
		$cited = static fn (array $request): array => array_map(static fn (array $rule): string => "{$rule['rule']} v{$rule['version']}", $request['ruleVersions']);
		self::assertSame(['annualLeaveDays v1', 'annualLeaveEligibility v1', 'annualLeaveBlock v1'], $cited($mine[1]));
		self::assertSame(['administrativeDays v1'], $cited($mine[0]));
		self::assertSame('Ley 19.378 art. 17', $mine[0]['ruleVersions'][0]['basis']);
	}

	public function testHrRegistersAnApprovedRequestFromPorRegistrarAndOnlyThenTheBalanceMoves(): void {
		$person = self::completed(self::$jefatura);
		$first = self::approved(self::$jefatura, $person, 'annualLeave', self::march(1, 0), self::march(1, 4));
		$second = self::approved(self::$jefatura, $person, 'administrativeDay', self::march(2, 0), self::march(2, 0));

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
		self::assertSame(['leaveType' => 'annualLeave', 'leaveTypeTitle' => 'Feriado legal', 'measure' => 'days', 'period' => self::$year, 'unit' => 'habiles', 'halves' => false, 'balance' => 10, 'granted' => 15, 'available' => 10],
			self::balance($person, 'annualLeave'), 'registration moves the Balance by the days Available had already set aside');
		self::assertSame([['leaveType' => 'annualLeave', 'period' => self::$year, 'date' => self::march(1, 0), 'quantity' => -5, 'request' => $first]],
			array_map(static fn (array $movement): array => array_intersect_key($movement, ['leaveType' => 0, 'period' => 0, 'date' => 0, 'quantity' => 0, 'request' => 0]),
				self::movements($person, 'kind', 'use')), 'one «Uso» Movement for the one year the Request touches');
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
		$id = self::approved(self::$jefatura, $person, 'administrativeDay', self::march(1, 0), self::march(1, 6));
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
		self::assertSame([-4], array_column(self::movements($person, 'kind', 'use'), 'quantity'), 'registration uses the adjusted days');
		self::assertSame([422, ['message' => 'Esta solicitud ya está registrada.']], $adjusts(['days' => 3, 'reason' => $reason]));
	}

	public function testOnlyAnApprovedRequestOfShiftStaffHasItsDaysChanged(): void {
		$regular = self::completed(self::$jefatura);
		$approved = self::approved(self::$jefatura, $regular, 'administrativeDay', self::march(1, 0), self::march(1, 1));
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
		$asked = self::sends($person, ['leaveType' => 'administrativeDay', 'from' => $monday, 'to' => $monday, 'half' => 'morning']);
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		self::assertSame(['morning', 0.5], [$asked['data']['request']['half'], $asked['data']['request']['days']]);
		self::assertSame(5.5, self::balance($person, 'administrativeDay')['available']);
		self::assertSame([true, false], [self::balance($person, 'administrativeDay')['halves'], self::balance($person, 'annualLeave')['halves']],
			'«Nueva solicitud» offers halves as each Balance says');
		$id = $asked['data']['request']['id'];
		self::assertSame(201, self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/approval")['status']);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status']);
		self::assertSame([-0.5], array_column(self::movements($person, 'kind', 'use'), 'quantity'), 'registration takes half a day off the Balance');

		$noDays = [422, ['message' => 'En esas fechas no hay días hábiles: son fines de semana o días feriados.']];
		self::assertSame($noDays, self::answer(self::sends($person, ['leaveType' => 'administrativeDay', 'from' => self::march(1, 5), 'to' => self::march(1, 5), 'half' => 'afternoon'])), 'a Saturday');
		self::assertSame($noDays, self::answer(self::sends($person, ['leaveType' => 'administrativeDay', 'from' => self::$year . '-01-01', 'to' => self::$year . '-01-01', 'half' => 'morning'])), 'Año Nuevo');
	}

	public function testAHalfDayIsOneDayOfALeaveTypeTakenInHalvesInTheMorningOrTheAfternoon(): void {
		$person = self::completed(self::$jefatura);
		$day = self::march(2, 1);
		$refused = static fn (array $query): array => self::answer(self::previews($person, ['from' => $day, 'to' => $day] + $query));

		self::assertSame([422, ['message' => 'Feriado legal: se pide por días enteros.']], $refused(['leaveType' => 'annualLeave', 'half' => 'morning']));
		self::assertSame([422, ['message' => 'Elige mañana o tarde para el medio día.']], $refused(['leaveType' => 'administrativeDay', 'half' => 'noon']));
		self::assertSame([422, ['message' => 'Elige el tipo de permiso.']], $refused(['unit' => 'habiles', 'half' => 'morning']));
		self::assertSame([422, ['message' => 'Un medio día empieza y termina el mismo día.']],
			self::answer(self::sends($person, ['leaveType' => 'administrativeDay', 'from' => $day, 'to' => self::march(2, 2), 'half' => 'afternoon'])));
		self::assertSame([422, ['message' => 'Feriado legal: se pide por días enteros.']], self::answer(self::sends($person, ['leaveType' => 'annualLeave', 'from' => $day, 'to' => $day, 'half' => 'afternoon'])));
		self::assertSame([422, ['message' => 'Elige mañana o tarde para el medio día.']], self::answer(self::sends($person, ['leaveType' => 'administrativeDay', 'from' => $day, 'to' => $day, 'half' => 'noon'])));
		self::assertSame([], self::mine($person), 'nothing refused was saved');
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
			['year' => $year, 'balance' => 15, 'inFlight' => 0, 'available' => 15],
			['year' => $next, 'balance' => 15, 'inFlight' => 0, 'available' => 15],
		], $preview['data']['available'], 'next year\'s Balance is what the Year close will grant');
		self::assertSame([], $preview['data']['errors']);

		$id = self::approved(self::$jefatura, $person, 'annualLeave', $from, $to);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status']);

		self::assertSame([
			['period' => $next, 'date' => "$next-01-01", 'quantity' => -$inNext, 'request' => $id],
			['period' => $year, 'date' => $from, 'quantity' => -$inYear, 'request' => $id],
		], array_map(static fn (array $movement): array => array_intersect_key($movement, ['period' => 0, 'date' => 0, 'quantity' => 0, 'request' => 0]),
			self::movements($person, 'kind', 'use')), 'one «Uso» Movement per year, each in its own period');
		self::assertSame([[$year, 15 - $inYear], [$next, -$inNext]], self::periods($person, 'annualLeave'),
			'«Mis días» answers the Balance of every open period: this year\'s, and next year\'s, which a Movement already reached');
	}

	public function testTheDaysOfARequestAcross31DecemberAreNotAdjusted(): void {
		$year = self::$year;
		$person = self::completed(self::$jefatura, ['shift' => true]);
		$id = self::approved(self::$jefatura, $person, 'administrativeDay', "$year-12-30", ($year + 1) . '-01-04');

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
		self::assertSame([], self::previews($person, ['from' => self::weekdayOf('february', 1, 0), 'to' => self::weekdayOf('february', 1, 1), 'leaveType' => 'annualLeave'])['data']['warnings'],
			'the year already has its block in flight');
	}

	public function testAnAccumulationIsAskedDecidedAndRegisteredLikeAnyRequestAndTakesNoDays(): void {
		$person = self::completed(self::$jefatura);
		$year = self::$year;
		self::assertSame(201, self::asks($person, 'annualLeave', self::march(1, 0), self::march(1, 1))['status']);
		$teammate = self::completed(self::$jefatura);
		$card = self::asks($teammate, 'annualLeave', "$year-12-28", "$year-12-31")['data']['request']['id'];
		$totals = static fn (): array => array_column(self::ocs(self::$officer, 'GET', self::API . '/totals?period=year&jefatura=' . self::$jefatura)['data']['totals'],
			null, 'leaveType')['annualLeave'];
		$before = $totals();

		$preview = self::ocs($person, 'GET', self::API . '/requests/accumulation/preview');

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame(['year' => $year, 'days' => 13, 'unit' => 'habiles', 'errors' => [], 'warnings' => []], $preview['data'], 'this year\'s Annual leave left after the Requests in flight, in its unit');
		$asked = self::ocs($person, 'POST', self::API . '/requests/accumulation', ['comment' => 'Quiero juntarlo con el del próximo año.'] + self::SIGNATURE);
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$request = $asked['data']['request'];
		self::assertSame(['accumulation', 'annualLeave', 'pending', 13, "$year-12-31", []], [$request['kind'], $request['leaveType'], $request['state'], $request['days'], $request['to'], $request['available']]);
		self::assertSame(['annualLeaveAccumulation'], array_column($request['ruleVersions'], 'rule'));
		self::assertSame([422, ['message' => "Ya pediste acumular tu feriado legal $year."]], self::answer(self::ocs($person, 'POST', self::API . '/requests/accumulation', ['comment' => ''] + self::SIGNATURE)));
		self::assertSame(["Ya pediste acumular tu feriado legal $year."], self::ocs($person, 'GET', self::API . '/requests/accumulation/preview')['data']['errors']);
		self::assertSame(13, self::balance($person, 'annualLeave')['available'], 'an Accumulation sets no days aside');
		self::assertSame("$person pide acumular su feriado legal $year", self::notification(self::$jefatura, $request['id'])['subject']);

		self::assertSame(201, self::ocs(self::$jefatura, 'POST', self::API . "/requests/{$request['id']}/approval")['status']);
		self::assertSame([], array_values(array_filter(self::ocs(self::$jefatura, 'GET', self::API . '/decisions')['data']['away'],
			static fn (array $away): bool => $away['request'] === $card && $away['absence']['person']['uid'] === $person)), 'an approved Accumulation is no day away on 31 December');
		self::assertSame([422, ['message' => 'Una acumulación no cuenta días: sus días no se ajustan.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/{$request['id']}/adjustment", ['days' => 2, 'reason' => 'Turno.'])));
		$registered = self::ocs(self::$officer, 'POST', self::API . "/requests/{$request['id']}/registration");

		self::assertSame(201, $registered['status'], json_encode($registered['data']));
		self::assertSame('registered', $registered['data']['request']['state']);
		self::assertIsInt($registered['data']['request']['folio']);
		self::assertSame([], self::movements($person, 'kind', 'use'), 'registering it writes no Movement');
		self::assertSame(15, self::balance($person, 'annualLeave')['balance']);
		self::assertSame($before, $totals(), '«Totales» counts no day of it');
		$member = array_column(self::ocs(self::$jefatura, 'GET', self::API . '/team')['data']['people'], null, 'uid')[$person];
		self::assertSame([], $member['absences'], '«Mi equipo» lists no absence for it');
		self::assertStringContainsString("Al cierre del año, tu feriado legal $year sin usar pasa a " . ($year + 1), self::notification($person, $request['id'])['message']);
	}

	public function testOnlyAPersonWithAnnualLeaveLeftAsksForAnAccumulation(): void {
		$year = self::$year;
		$asks = static fn (string $person): array => self::answer(self::ocs($person, 'POST', self::API . '/requests/accumulation', ['comment' => ''] + self::SIGNATURE));
		self::assertSame([422, ['message' => 'Recursos Humanos todavía no completa tu ficha: cuando lo haga, podrás pedir días.']], $asks(self::person()));
		self::assertSame([422, ['message' => 'Estás a honorarios: sin feriado legal ni días administrativos. Para ausentarte, envía un aviso de ausencia a tu jefatura.']],
			$asks(self::completed(self::$jefatura, ['regime' => 'honorarios'])));
		self::assertSame([422, ['message' => sprintf('Tendrás feriado legal desde el 2 de enero de %d, al cumplir más de un año de servicio.', $year + 1)]],
			$asks(self::completed(self::$jefatura, ['startDate' => "$year-01-01", 'regimeFrom' => "$year-01-01", 'priorMonths' => 0])));
		self::assertSame([422, ['message' => "Recursos Humanos aún no fija tus días administrativos de $year: ingresaste a mitad de año."]],
			$asks(self::completed(self::$jefatura, ['startDate' => "$year-03-02", 'regimeFrom' => "$year-03-02", 'priorMonths' => 0])));
		$person = self::completed(self::$jefatura);
		self::assertSame(201, self::asks($person, 'annualLeave', self::weekdayOf('february', 1, 0), self::weekdayOf('february', 3, 4))['status'], 'all 15 days in flight');

		self::assertSame([422, ['message' => "No te queda feriado legal $year sin usar para acumular."]], $asks($person));
		self::assertSame([422, ['message' => 'El comentario va en a lo más 1000 caracteres.']],
			self::answer(self::ocs(self::completed(self::$jefatura), 'POST', self::API . '/requests/accumulation', ['comment' => str_repeat('a', 1001)] + self::SIGNATURE)));
	}

	public function testThePersonWithdrawsAPendingRequestWhichLeavesNoMovementAndFreesAvailable(): void {
		$person = self::completed(self::$jefatura);
		$id = self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 1))['data']['request']['id'];
		$movements = self::ocs($person, 'GET', self::API . '/me')['data']['person']['movements'];
		self::assertSame(4, self::balance($person, 'administrativeDay')['available']);

		self::assertSame(403, self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/withdrawal")['status'], 'the decider decides, the person withdraws');
		self::assertSame(403, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/withdrawal")['status']);
		self::assertSame(404, self::ocs(self::person(), 'POST', self::API . "/requests/$id/withdrawal")['status']);
		self::assertSame(404, self::ocs($person, 'POST', self::API . '/requests/2147483000/withdrawal')['status']);

		$withdrawn = self::ocs($person, 'POST', self::API . "/requests/$id/withdrawal");

		self::assertSame(201, $withdrawn['status'], json_encode($withdrawn['data']));
		self::assertSame('withdrawn', $withdrawn['data']['request']['state']);
		self::assertSame(['kind' => 'withdrawn', 'actor' => $person, 'capacity' => null, 'delegation' => null, 'note' => null], self::trail($withdrawn['data']['request'])[1]);
		self::assertSame(['balance' => 6, 'available' => 6], array_intersect_key(self::balance($person, 'administrativeDay'), ['balance' => 0, 'available' => 0]));
		self::assertSame($movements, self::ocs($person, 'GET', self::API . '/me')['data']['person']['movements'], 'a Withdraw writes no Movement');
		self::assertNotContains($id, self::toDecide(self::$jefatura));
		self::assertSame(["$person desistió de su solicitud"], array_column(self::notifications(self::$jefatura, $id), 'subject'),
			'the decider is told, and the ask leaves their notifications');
		self::assertSame(201, self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 1))['status'], 'a withdrawn Request overlaps nothing');
		self::assertSame([422, ['message' => 'Solo se desiste de una solicitud que nadie ha decidido; si ya está aprobada, pide su anulación.']],
			self::answer(self::ocs($person, 'POST', self::API . "/requests/$id/withdrawal")));
		$approved = self::approved(self::$jefatura, $person, 'administrativeDay', self::march(2, 0), self::march(2, 0));
		self::assertSame(422, self::ocs($person, 'POST', self::API . "/requests/$approved/withdrawal")['status'], 'an approved Request is not withdrawn');
	}

	public function testAConfirmedCancellationOfARegisteredRequestReturnsTheDaysByAnAnulacionMovementOnceHrRegistersIt(): void {
		$person = self::completed(self::$jefatura);
		[$id, $from, $to] = self::approvedAhead($person, 'annualLeave');
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status']);
		self::assertSame(['balance' => 10, 'inFlight' => 0, 'available' => 10], self::availableIn($person, 'annualLeave', $from, $to));

		$asked = self::ocs($person, 'POST', self::API . "/requests/$id/cancellation");

		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		self::assertSame(['registered', 'asked'], [$asked['data']['request']['state'], $asked['data']['request']['cancellation']]);
		self::assertSame(['kind' => 'cancellationAsked', 'actor' => $person, 'capacity' => null, 'delegation' => null, 'note' => null], self::trail($asked['data']['request'])[3]);
		self::assertSame("$person pide anular su solicitud", self::notification(self::$jefatura, $id)['subject']);
		self::assertContains($id, self::toDecide(self::$jefatura), '«Por decidir» lists the Cancellation');
		self::assertSame(403, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/cancellation/confirmation")['status'], 'HR registers, it does not confirm');
		self::assertSame(403, self::ocs($person, 'POST', self::API . "/requests/$id/cancellation/confirmation")['status']);
		self::assertSame(404, self::ocs(self::person(), 'POST', self::API . "/requests/$id/cancellation/confirmation")['status']);
		foreach (['confirmation' => self::$jefatura, 'non-confirmation' => self::$jefatura, 'registration' => self::$officer] as $step => $who) {
			self::assertSame(404, self::ocs($who, 'POST', self::API . "/requests/2147483000/cancellation/$step", ['reason' => 'Sin motivo.'])['status'], $step);
		}
		self::assertSame([422, ['message' => 'Solo se registra una anulación confirmada por quien decide la solicitud.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$id/cancellation/registration")));

		$confirmed = self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/cancellation/confirmation");

		self::assertSame(201, $confirmed['status'], json_encode($confirmed['data']));
		self::assertSame(['registered', 'confirmed'], [$confirmed['data']['request']['state'], $confirmed['data']['request']['cancellation']]);
		self::assertSame(['kind' => 'cancellationConfirmed', 'actor' => self::$jefatura, 'capacity' => 'delegation', 'delegation' => ['number' => '1234', 'date' => self::$year . '-01-01'], 'note' => null],
			self::trail($confirmed['data']['request'])[4]);
		self::assertSame([422, ['message' => 'No hay una anulación pedida por decidir en esta solicitud.']],
			self::answer(self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/cancellation/confirmation")));
		self::assertNotContains($id, self::toDecide(self::$jefatura));
		self::assertNull(self::notification(self::$jefatura, $id), 'the decided Cancellation leaves the decider\'s notifications');
		self::assertSame(['balance' => 10, 'inFlight' => 0, 'available' => 10], self::availableIn($person, 'annualLeave', $from, $to), 'only HR\'s registration returns the days');
		self::assertContains($id, array_column(self::ocs(self::$officer, 'GET', self::API . '/registrations')['data']['requests'], 'id'), '«Por registrar» lists the confirmed Cancellation');
		self::assertSame(403, self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/cancellation/registration")['status']);

		$cancelled = self::ocs(self::$officer, 'POST', self::API . "/requests/$id/cancellation/registration");

		self::assertSame(201, $cancelled['status'], json_encode($cancelled['data']));
		self::assertSame('cancelled', $cancelled['data']['request']['state']);
		self::assertSame(['kind' => 'cancellationRegistered', 'actor' => self::$officer, 'capacity' => null, 'delegation' => null, 'note' => null], self::trail($cancelled['data']['request'])[5]);
		$folio = $cancelled['data']['request']['folio'];
		$next = self::$year + 1;
		self::assertSame([['period' => $next, 'date' => $from, 'quantity' => 5, 'request' => $id, 'actor' => self::$officer,
			'reason' => sprintf('Anulación del folio %d: Feriado legal, del %d al %d de marzo de %d.', $folio, (int)substr($from, 8), (int)substr($to, 8), $next)]],
			array_map(static fn (array $movement): array => ['period' => $movement['period'], 'date' => $movement['date'], 'quantity' => $movement['quantity'],
				'request' => $movement['request'], 'actor' => $movement['actor']['uid'], 'reason' => $movement['reason']], self::movements($person, 'kind', 'cancellation')),
			'one «Anulación» Movement gives back the days of the «Uso» it undoes');
		self::assertSame(['balance' => 15, 'inFlight' => 0, 'available' => 15], self::availableIn($person, 'annualLeave', $from, $to));
		self::assertNotContains($id, array_column(self::ocs(self::$officer, 'GET', self::API . '/registrations')['data']['requests'], 'id'));
		self::assertSame([422, ['message' => 'Esta anulación ya está registrada.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$id/cancellation/registration")));
		$notice = self::notification($person, $id);
		self::assertSame(self::$officer . ' registró la anulación de tu solicitud', $notice['subject']);
		self::assertStringContainsString('los días vuelven a tu disponible', $notice['message']);
	}

	public function testAConfirmedCancellationOfAnApprovedRequestFreesAvailableWithoutAMovement(): void {
		$person = self::completed(self::$jefatura);
		[$id, $from, $to] = self::approvedAhead($person, 'administrativeDay');
		self::assertSame(201, self::ocs($person, 'POST', self::API . "/requests/$id/cancellation")['status']);
		self::assertSame(201, self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/cancellation/confirmation")['status']);
		self::assertSame(['balance' => 6, 'inFlight' => 5, 'available' => 1], self::availableIn($person, 'administrativeDay', $from, $to));

		self::assertSame([422, ['message' => 'Esta solicitud tiene una anulación confirmada: registra la anulación.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")));
		$cancelled = self::ocs(self::$officer, 'POST', self::API . "/requests/$id/cancellation/registration");

		self::assertSame(201, $cancelled['status'], json_encode($cancelled['data']));
		self::assertSame(['cancelled', null], [$cancelled['data']['request']['state'], $cancelled['data']['request']['folio']]);
		self::assertSame([], self::movements($person, 'kind', 'cancellation'), 'an unregistered Request took no days, so none come back');
		self::assertSame(['balance' => 6, 'inFlight' => 0, 'available' => 6], self::availableIn($person, 'administrativeDay', $from, $to));
	}

	public function testNotConfirmingACancellationNeedsAReasonAndLeavesTheRequestAsItWas(): void {
		$person = self::completed(self::$jefatura);
		[$id, $from, $to] = self::approvedAhead($person, 'annualLeave');
		self::assertSame(201, self::ocs($person, 'POST', self::API . "/requests/$id/cancellation")['status']);
		$refuses = static fn (string $reason): array => self::answer(self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/cancellation/non-confirmation", ['reason' => $reason]));
		$reason = 'Esa semana ya está cubierta con tu reemplazo: mantengamos tu feriado.';

		self::assertSame([422, ['message' => 'Escribe el motivo: la persona lo ve en su solicitud.']], $refuses('  '));
		self::assertSame([422, ['message' => 'El motivo va en a lo más 1000 caracteres.']], $refuses(str_repeat('a', 1001)));
		self::assertSame(403, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/cancellation/non-confirmation", ['reason' => $reason])['status']);

		[$status, $data] = $refuses($reason);

		self::assertSame(201, $status, json_encode($data));
		self::assertSame(['approved', 'notConfirmed'], [$data['request']['state'], $data['request']['cancellation']]);
		self::assertSame(['kind' => 'cancellationNotConfirmed', 'actor' => self::$jefatura, 'capacity' => 'delegation', 'delegation' => ['number' => '1234', 'date' => self::$year . '-01-01'], 'note' => $reason],
			self::trail($data['request'])[3]);
		self::assertSame(['balance' => 15, 'inFlight' => 5, 'available' => 10], self::availableIn($person, 'annualLeave', $from, $to), 'still approved, still in flight');
		$notice = self::notification($person, $id);
		self::assertSame(self::$jefatura . ' no confirmó la anulación de tu solicitud', $notice['subject']);
		self::assertStringContainsString("«{$reason}»", $notice['message']);
		self::assertSame([422, ['message' => 'Solo se registra una anulación confirmada por quien decide la solicitud.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$id/cancellation/registration")));
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status'], 'HR registers it as before');
		self::assertSame(201, self::ocs($person, 'POST', self::API . "/requests/$id/cancellation")['status'], 'the person may ask again');
	}

	public function testACancellationIsAskedOnlyByThePersonOfAnApprovedRequestBeforeItsDatesStart(): void {
		$person = self::completed(self::$jefatura);
		$year = self::$year;
		$started = self::approved(self::$jefatura, $person, 'annualLeave', "$year-01-01", "$year-01-07");
		$pending = self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 0))['data']['request']['id'];
		[$ahead] = self::approvedAhead($person, 'administrativeDay');
		$asks = static fn (int $id, ?string $who = null): array => self::answer(self::ocs($who ?? $person, 'POST', self::API . "/requests/$id/cancellation"));

		self::assertSame([422, ['message' => 'Esta solicitud ya empezó: desde su primer día, solo Recursos Humanos la corrige.']], $asks($started));
		self::assertSame([422, ['message' => 'Solo se pide la anulación de una solicitud aprobada; si nadie la ha decidido, desiste de ella.']], $asks($pending));
		self::assertSame(403, $asks($ahead, self::$jefatura)[0]);
		self::assertSame(403, $asks($ahead, self::$officer)[0]);
		self::assertSame(404, $asks($ahead, self::person())[0]);
		self::assertSame(404, $asks(2147483000)[0]);
		self::assertSame(201, $asks($ahead)[0]);
		self::assertSame([422, ['message' => 'La anulación de esta solicitud ya está pedida.']], $asks($ahead));
	}

	public function testEveryLegalLeaveTypeIsListedWithItsUnitItsFixedDaysAndBereavementsRelationships(): void {
		$listed = self::ocs(self::person(), 'GET', self::API . '/leave-types');

		self::assertSame(200, $listed['status'], json_encode($listed['data']));
		// The Local leave types other tests add come after the seven Legal ones.
		$types = array_slice(array_column($listed['data']['leaveTypes'], null, 'id'), 0, 7);
		self::assertSame(['annualLeave', 'administrativeDay', 'training', 'unpaidLeave', 'marriage', 'bereavement', 'birth'], array_keys($types));
		self::assertSame([
			'annualLeave' => ['habiles', null, true],
			'administrativeDay' => ['habiles', null, true],
			'training' => ['habiles', null, true],
			'unpaidLeave' => ['corridos', null, false],
			'marriage' => ['habiles', 5, false],
			'bereavement' => [null, null, false],
			'birth' => ['habiles', 5, false],
		], array_map(static fn (array $type): array => [$type['unit'], $type['days'], $type['balance']], $types));
		self::assertSame([
			['id' => 'child', 'title' => 'Hijo o hija', 'unit' => 'corridos', 'days' => 10],
			['id' => 'spouse', 'title' => 'Cónyuge o conviviente civil', 'unit' => 'corridos', 'days' => 7],
			['id' => 'childInGestation', 'title' => 'Hijo o hija en gestación', 'unit' => 'habiles', 'days' => 7],
			['id' => 'parentOrSibling', 'title' => 'Padre, madre, hermano o hermana', 'unit' => 'habiles', 'days' => 4],
		], $types['bereavement']['relationships']);
	}

	/** @return array<string, array{string, ?string, string, int, array{int, int}, array{int, int}}> type, relationship, unit, days, first and last day as march() weeks and offsets */
	public static function fixedLengths(): array {
		return [
			'marriage' => ['marriage', null, 'habiles', 5, [1, 0], [1, 4]],
			'marriage from a Saturday' => ['marriage', null, 'habiles', 5, [1, 5], [2, 4]],
			'birth' => ['birth', null, 'habiles', 5, [1, 0], [1, 4]],
			'bereavement of a child' => ['bereavement', 'child', 'corridos', 10, [1, 0], [2, 2]],
			'bereavement of a spouse' => ['bereavement', 'spouse', 'corridos', 7, [1, 0], [1, 6]],
			'bereavement of a child in gestation' => ['bereavement', 'childInGestation', 'habiles', 7, [1, 0], [2, 1]],
			'bereavement of a parent or sibling' => ['bereavement', 'parentOrSibling', 'habiles', 4, [1, 0], [1, 3]],
		];
	}

	/**
	 * @dataProvider fixedLengths
	 * @param array{int, int} $first
	 * @param array{int, int} $last
	 */
	public function testAFixedLengthLeaveEndsWhereItsDaysRunOutInItsUnit(string $type, ?string $relationship, string $unit, int $days, array $first, array $last): void {
		$person = self::completed(self::$jefatura);
		$from = self::march(...$first);
		$asked = array_filter(['leaveType' => $type, 'from' => $from, 'relationship' => $relationship]);

		$preview = self::previews($person, $asked);
		$request = self::sends($person, $asked);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([self::march(...$last), $days, $unit, [], []],
			[$preview['data']['to'], $preview['data']['days'], $preview['data']['unit'], $preview['data']['errors'], $preview['data']['available']]);
		self::assertSame(201, $request['status'], json_encode($request['data']));
		self::assertSame([$from, self::march(...$last), $days, $unit, $relationship, 'pending'],
			[$request['data']['request']['from'], $request['data']['request']['to'], $request['data']['request']['days'], $request['data']['request']['unit'],
				$request['data']['request']['relationship'], $request['data']['request']['state']]);
	}

	public function testAFixedLengthLeaveRefusesAnEndOtherThanItsOwnAndBereavementNeedsItsRelationship(): void {
		$person = self::completed(self::$jefatura);
		$from = self::march(1, 0);
		$monday = (int)substr($from, 8);
		$refused = static fn (string $message): array => [[422, ['message' => $message]], [422, ['message' => $message]]];
		// The send and the live count refuse alike.
		$both = static fn (array $asked): array => [self::answer(self::sends($person, $asked + ['from' => $from])), self::answer(self::previews($person, $asked + ['from' => $from]))];

		self::assertSame($refused(sprintf('Matrimonio o unión civil: son 5 días hábiles desde el %d de marzo de %d, hasta el %d de marzo de %d.', $monday, self::$year, $monday + 4, self::$year)),
			$both(['leaveType' => 'marriage', 'to' => self::march(1, 3)]));
		self::assertSame($refused('Elige el parentesco con la persona fallecida.'), $both(['leaveType' => 'bereavement']));
		self::assertSame($refused('Elige el parentesco con la persona fallecida.'), $both(['leaveType' => 'bereavement', 'relationship' => 'cousin']));
		self::assertSame($refused('Solo el permiso por fallecimiento lleva parentesco.'), $both(['leaveType' => 'birth', 'relationship' => 'child']));
		self::assertSame($refused(sprintf('Todavía no está la lista de días feriados de %d.', self::$year + 3)),
			$both(['leaveType' => 'birth', 'from' => (self::$year + 3) . '-03-01']));
		self::assertSame($refused('Elige el tipo de permiso.'), $both(['leaveType' => 'overtime']));
	}

	public function testMarriageWarnsWithoutRefusingWhenItStartsWithinThirtyDays(): void {
		$person = self::completed(self::$jefatura);
		$soon = (new DateTimeImmutable(sprintf('first monday of january %d', self::$year), new DateTimeZone('UTC')))->format('Y-m-d');
		$warning = sprintf('Matrimonio o unión civil: la ley pide avisar con 30 días de anticipación, y esta solicitud empieza el %d de enero de %d.', (int)substr($soon, 8), self::$year);
		$preview = static fn (string $from): array => self::previews($person, ['leaveType' => 'marriage', 'from' => $from])['data'];

		self::assertSame([[$warning], []], [$preview($soon)['warnings'], $preview($soon)['errors']], 'a first day within 30 days of today, or past, warns');
		self::assertSame([[], []], [$preview(self::march(1, 0, self::$year + 1))['warnings'], $preview(self::march(1, 0, self::$year + 1))['errors']]);
		self::assertSame(201, self::sends($person, ['leaveType' => 'marriage', 'from' => $soon])['status'], 'the warning never refuses');
	}

	public function testUnpaidLeaveAboveNinetyDiasCorridosInTheYearIsRefusedCountingRegisteredAndInFlightRequests(): void {
		$person = self::completed(self::$jefatura);
		$year = self::$year;
		$registered = self::approved(self::$jefatura, $person, 'unpaidLeave', "$year-04-01", "$year-05-30");
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$registered/registration")['status']);
		self::assertSame(201, self::asks($person, 'unpaidLeave', "$year-06-01", "$year-06-20")['status']);
		$reason = sprintf('%d: con esta solicitud sumas 91 días corridos sin goce de remuneraciones, y el máximo del año es 90 días corridos.', $year);

		$preview = self::previews($person, ['leaveType' => 'unpaidLeave', 'from' => "$year-07-01", 'to' => "$year-07-11"]);

		self::assertSame([200, 11, 'corridos', [$reason]], [$preview['status'], $preview['data']['days'], $preview['data']['unit'], $preview['data']['errors']]);
		self::assertSame([422, ['message' => $reason]], self::answer(self::asks($person, 'unpaidLeave', "$year-07-01", "$year-07-11")));
		self::assertSame(201, self::asks($person, 'unpaidLeave', "$year-07-01", "$year-07-10")['status'], '60 + 20 + 10 is the most of the year');
		self::assertSame([], self::movements($person, 'kind', 'use'), 'a Leave type without a Balance writes no Movement');
	}

	public function testTrainingIsAskedAgainstItsFiveDaysAYear(): void {
		$person = self::completed(self::$jefatura);

		self::assertSame([422, ['message' => sprintf('%d: pides 6 días hábiles y tu disponible es 5: saldo 5.', self::$year)]],
			self::answer(self::asks($person, 'training', self::march(1, 0), self::march(2, 0))));
		self::assertSame(201, self::asks($person, 'training', self::march(1, 0), self::march(1, 4))['status']);
		self::assertSame(0, self::balance($person, 'training')['available']);
	}

	public function testHrAndTheJefaturaEnterARequestOnSomeonesBehalfWhichGoesThroughTheSameFlow(): void {
		$person = self::completed(self::$jefatura);
		$colleague = self::completed(self::person());
		$forPerson = static fn (string $who, string $from, ?string $as = null): array => self::sends($who,
			['leaveType' => 'administrativeDay', 'from' => $from, 'to' => $from, 'uid' => $as ?? $person]);

		$preview = self::previews(self::$officer, ['leaveType' => 'annualLeave', 'from' => self::march(1, 0), 'to' => self::march(1, 0), 'uid' => $person]);
		$byHr = $forPerson(self::$officer, self::march(1, 0));
		$byJefatura = $forPerson(self::$jefatura, self::march(1, 1));

		self::assertSame([200, [], 15], [$preview['status'], $preview['data']['errors'], $preview['data']['available'][0]['balance']], 'the preview counts against the person\'s days');
		foreach ([[$byHr, self::$officer], [$byJefatura, self::$jefatura]] as [$entered, $by]) {
			self::assertSame(201, $entered['status'], json_encode($entered['data']));
			self::assertSame([$person, $by, $by], [$entered['data']['request']['person']['uid'], $entered['data']['request']['enteredBy']['uid'],
				self::trail($entered['data']['request'])[0]['actor']]);
		}
		$id = $byHr['data']['request']['id'];
		self::assertSame([$byJefatura['data']['request']['id'], $id], array_column(self::mine($person), 'id'),
			'the person reads them among their own');
		self::assertNotNull(self::notification(self::$jefatura, $id), 'the decider hears of it');
		$approved = self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/approval");
		self::assertSame([201, 'approved'], [$approved['status'], $approved['data']['request']['state'] ?? null]);
		self::assertSame(4, self::balance($person, 'administrativeDay')['available']);

		$own = $forPerson($person, self::march(1, 2));
		self::assertSame([201, null], [$own['status'], $own['data']['request']['enteredBy']], 'the person\'s own account is their own Request');
		$refusal = [404, ['message' => 'No encontramos a esa persona entre las que puedes ingresar solicitudes: Recursos Humanos ingresa por cualquiera, y cada jefatura, por las personas a su cargo.']];
		self::assertSame($refusal, self::answer($forPerson($colleague, self::march(1, 3))), 'only HR and the person\'s Jefatura');
		self::assertSame($refusal, self::answer($forPerson(self::$officer, self::march(1, 3), self::nobody())), 'an account with no record');
		self::assertSame($refusal[0], self::previews($colleague, ['leaveType' => 'annualLeave', 'from' => self::march(1, 3), 'to' => self::march(1, 3), 'uid' => $person])['status']);
	}

	public function testEnNombreDeListsEveryoneForHrTheJefaturasPeopleForAJefaturaAndNobodyForTheRest(): void {
		$person = self::completed(self::$jefatura);
		$colleague = self::completed(self::person());
		$listed = static fn (string $who): array => array_column(self::ocs($who, 'GET', self::API . '/requests/on-behalf')['data']['people'], 'name', 'uid');

		self::assertArrayHasKey($person, $listed(self::$officer));
		self::assertArrayHasKey($colleague, $listed(self::$officer));
		self::assertArrayHasKey($person, $listed(self::$jefatura));
		self::assertArrayNotHasKey($colleague, $listed(self::$jefatura));
		self::assertSame([], $listed($person));
	}

	public function testARequestForDaysAlreadyPastIsMarkedIngresadaDespues(): void {
		$person = self::completed(self::$jefatura);
		$asks = static fn (int $year): array => self::sends($person, ['leaveType' => 'bereavement', 'relationship' => 'child', 'from' => "$year-03-02"]);

		$past = $asks(self::$year - 1);
		$ahead = $asks(self::$year + 1);

		self::assertSame([201, true], [$past['status'], $past['data']['request']['late'] ?? null], json_encode($past['data']));
		self::assertSame([201, false], [$ahead['status'], $ahead['data']['request']['late'] ?? null]);
		self::assertSame([false, true], array_column(self::mine($person), 'late'), '«Mis solicitudes» carries the mark');
	}

	public function testAPersonOnHonorariosOnlyInformsAnAbsenceWhichTheirJefaturaAcknowledgesWithoutABalance(): void {
		$person = self::completed(self::$jefatura, ['regime' => 'honorarios']);
		foreach (['annualLeave', 'administrativeDay'] as $type) {
			self::assertSame([422, ['message' => 'Estás a honorarios: sin feriado legal ni días administrativos. Para ausentarte, envía un aviso de ausencia a tu jefatura.']],
				self::answer(self::asks($person, $type, self::march(1, 0), self::march(1, 0))));
		}

		$types = array_column(self::ocs($person, 'GET', self::API . '/leave-types')['data']['leaveTypes'], 'id');
		self::assertSame('absenceNotice', end($types), '«Nueva solicitud» lists the Absence notice last');
		$informed = self::asks($person, 'absenceNotice', self::march(1, 4), self::march(2, 0));

		self::assertSame(201, $informed['status'], json_encode($informed['data']));
		$notice = $informed['data']['request'];
		$id = $notice['id'];
		self::assertSame(['informed', 'Aviso de ausencia', 'corridos', 4, []], [$notice['state'], $notice['leaveTypeTitle'], $notice['unit'], $notice['days'], $notice['available']]);
		self::assertSame([['kind' => 'informed', 'actor' => $person, 'capacity' => null, 'delegation' => null, 'note' => null]], self::trail($notice));
		self::assertSame([], self::ocs($person, 'GET', self::API . '/me')['data']['person']['movements'], 'a notice writes no Movement');
		self::assertSame($person . ' informa una ausencia', self::notification(self::$jefatura, $id)['subject'] ?? null);
		self::assertContains($id, self::toDecide(self::$jefatura), '«Por decidir» lists the notice');

		self::assertSame(404, self::ocs(self::person(), 'POST', self::API . "/requests/$id/acknowledgement")['status']);
		self::assertSame([403, ['message' => 'Esta solicitud no la decides tú: la decide la jefatura directa de la persona o quien la subroga; sin jefatura o mientras Recursos Humanos no registre la delegación, el Director/a o, si falta, el Subdirector/a.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$id/acknowledgement")));
		$acknowledged = self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/acknowledgement");

		self::assertSame(201, $acknowledged['status'], json_encode($acknowledged['data']));
		self::assertSame('acknowledged', $acknowledged['data']['request']['state']);
		self::assertSame(['kind' => 'acknowledged', 'actor' => self::$jefatura, 'capacity' => null, 'delegation' => null, 'note' => null],
			self::trail($acknowledged['data']['request'])[1]);
		self::assertNotContains($id, self::toDecide(self::$jefatura));
		self::assertNull(self::notification(self::$jefatura, $id), 'the notice leaves the Jefatura\'s notifications');
		self::assertSame([422, ['message' => 'Solo se toma conocimiento de un aviso de ausencia informado.']],
			self::answer(self::ocs(self::$jefatura, 'POST', self::API . "/requests/$id/acknowledgement")));
	}

	public function testOnlyAPersonOnHonorariosInformsAnAbsenceAndAnAskedRequestIsNoNotice(): void {
		$person = self::completed(self::$jefatura);
		$asked = ['leaveType' => 'absenceNotice', 'from' => self::march(1, 0), 'to' => self::march(1, 0)];
		$refusal = 'El aviso de ausencia es para quienes están a honorarios: pide el tipo de permiso que corresponde.';

		self::assertSame([422, ['message' => $refusal]], self::answer(self::sends($person, $asked)));
		self::assertSame([$refusal], self::previews($person, $asked)['data']['errors']);
		$pending = self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 0))['data']['request']['id'];
		self::assertSame([422, ['message' => 'Solo se toma conocimiento de un aviso de ausencia informado.']],
			self::answer(self::ocs(self::$jefatura, 'POST', self::API . "/requests/$pending/acknowledgement")));
	}

	public function testHrRecordsASickLeaveByDatesOnlyRegisteredAtOnceWhichEveryoneButThePersonAndHrReadsAsAusente(): void {
		$person = self::person();
		self::completes(self::$officer, $person, ['jefatura' => self::$jefatura]);
		// Saturday to Tuesday: a Sick leave counts in días corridos.
		$from = self::march(1, 5);
		$to = self::march(2, 1);
		foreach ([$person, self::$jefatura] as $other) {
			self::assertSame([403, ['message' => 'Solo Recursos Humanos registra las licencias médicas.']],
				self::answer(self::recordsSickLeave($other, ['uid' => $person, 'from' => $from, 'to' => $to])));
		}

		$recorded = self::recordsSickLeave(self::$officer, ['uid' => $person, 'from' => $from, 'to' => $to, 'comment' => 'Diagnóstico']);

		self::assertSame(201, $recorded['status'], json_encode($recorded['data']));
		$sick = $recorded['data']['request'];
		self::assertSame(['sickLeave', 'Licencia médica', 'registered', 'corridos', 4, null, null, self::$officer],
			[$sick['leaveType'], $sick['leaveTypeTitle'], $sick['state'], $sick['unit'], $sick['days'], $sick['comment'], $sick['folio'], $sick['enteredBy']['uid'] ?? null]);
		self::assertSame([['kind' => 'registered', 'actor' => self::$officer, 'capacity' => null, 'delegation' => null, 'note' => null]], self::trail($sick));
		self::assertSame(['sickLeaveDays'], array_column($sick['ruleVersions'], 'rule'));
		self::assertSame([], self::movements($person, 'leaveType', 'sickLeave'), 'a Sick leave writes no Movement');
		self::assertSame(15, self::balance($person, 'annualLeave')['balance']);
		self::assertNotContains($sick['id'], array_column(self::ocs(self::$officer, 'GET', self::API . '/registrations')['data']['requests'], 'id'), 'nothing waits to be registered');

		$id = $sick['id'];
		$reads = static fn (string $reader): array => array_intersect_key(self::ocs($reader, 'GET', self::API . "/requests/$id")['data']['request'],
			['leaveType' => 0, 'leaveTypeTitle' => 0, 'from' => 0, 'to' => 0, 'comment' => 0, 'enteredBy' => 0, 'ruleVersions' => 0, 'trail' => 0]);
		self::assertSame(['sickLeave', 'Licencia médica'], array_values(array_intersect_key($reads($person), ['leaveType' => 0, 'leaveTypeTitle' => 0])));
		self::assertSame('sickLeave', $reads(self::$officer)['leaveType']);
		self::assertSame(['leaveType' => 'absent', 'leaveTypeTitle' => 'Ausente', 'from' => $from, 'to' => $to, 'comment' => null, 'enteredBy' => null, 'ruleVersions' => [], 'trail' => []],
			$reads(self::$jefatura), 'the Jefatura reads «Ausente» and the dates, nothing else');
		self::assertSame('sickLeave', self::mine($person)[0]['leaveType']);
	}

	public function testNobodyAsksForASickLeaveOrItsCancellationAndHrRecordsOneOnlyWithRealDatesForSomeoneWithARecord(): void {
		$person = self::person();
		self::completes(self::$officer, $person, ['jefatura' => self::$jefatura]);
		$next = self::$year + 1;

		self::assertSame([422, ['message' => 'La licencia médica la registra Recursos Humanos, solo con sus fechas.']],
			self::answer(self::asks($person, 'sickLeave', self::march(1, 0), self::march(1, 0))));
		self::assertSame(404, self::recordsSickLeave(self::$officer, ['uid' => self::nobody(), 'from' => self::march(1, 0), 'to' => self::march(1, 0)])['status']);
		self::assertSame([422, ['message' => 'Elige la fecha de inicio.']],
			self::answer(self::recordsSickLeave(self::$officer, ['uid' => $person, 'from' => 'mañana', 'to' => self::march(1, 0)])));
		self::assertSame([422, ['message' => 'La fecha de término es anterior a la de inicio.']],
			self::answer(self::recordsSickLeave(self::$officer, ['uid' => $person, 'from' => self::march(1, 1), 'to' => self::march(1, 0)])));

		$ahead = self::recordsSickLeave(self::$officer, ['uid' => $person, 'from' => self::march(1, 0, $next), 'to' => self::march(1, 0, $next)])['data']['request']['id'];
		self::assertSame([422, ['message' => 'La licencia médica la corrige Recursos Humanos.']],
			self::answer(self::ocs($person, 'POST', self::API . "/requests/$ahead/cancellation")));
	}

	public function testEveryNewRequestIsRefusedWithoutAWrittenSignatureAndKeepsItTrimmedForWhoReadsIt(): void {
		$person = self::completed(self::$jefatura);
		$fees = self::completed(self::$jefatura, ['regime' => 'honorarios']);
		$day = ['leaveType' => 'administrativeDay', 'from' => self::march(3, 0), 'to' => self::march(3, 0)];
		// Each way a Request is made: who reads it back, and what the send answers with these fields of the written signature.
		$ways = [
			'asked' => [$person, static fn (array $signed): array => self::sends($person, $signed + $day)],
			'on behalf' => [self::$officer, static fn (array $signed): array => self::sends(self::$officer, $signed + ['uid' => $person, 'from' => self::march(3, 1), 'to' => self::march(3, 1)] + $day)],
			'Accumulation' => [$person, static fn (array $signed): array => self::ocs($person, 'POST', self::API . '/requests/accumulation', $signed + ['comment' => ''] + self::SIGNATURE)],
			'Absence notice' => [$fees, static fn (array $signed): array => self::sends($fees, $signed + ['leaveType' => 'absenceNotice'] + $day)],
			'Sick leave' => [self::$officer, static fn (array $signed): array => self::recordsSickLeave(self::$officer, $signed + ['uid' => $person, 'from' => self::march(4, 0), 'to' => self::march(4, 0)])],
		];
		$blank = [422, ['message' => 'Escribe los nombres y los apellidos.']];
		$long = [422, ['message' => 'Los nombres y los apellidos van en a lo más 200 caracteres cada uno.']];
		$atLimit = str_repeat('ñ', 200);
		foreach ($ways as $way => [$reader, $send]) {
			self::assertSame($blank, self::answer($send(['givenNames' => ''])), $way);
			self::assertSame($blank, self::answer($send(['surnames' => '  '])), $way);
			self::assertSame($long, self::answer($send(['givenNames' => $atLimit . 'ñ'])), $way);
			self::assertSame($long, self::answer($send(['surnames' => $atLimit . 'ñ'])), $way);

			$sent = $send(['givenNames' => " $atLimit ", 'surnames' => "  Rojas Díaz\n"]);

			self::assertSame(201, $sent['status'], $way . ' ' . json_encode($sent['data']));
			$written = ['givenNames' => $atLimit, 'surnames' => 'Rojas Díaz'];
			self::assertSame($written, $sent['data']['request']['writtenSignature'], $way);
			self::assertSame($written, self::ocs($reader, 'GET', self::API . '/requests/' . $sent['data']['request']['id'])['data']['request']['writtenSignature'], $way);
		}
		// The Jefatura reads the Sick leave as «Ausente», so without its written signature; the person reads it.
		$sick = self::mine($person)[0]['id'];
		$read = static fn (string $viewer): array => self::ocs($viewer, 'GET', self::API . "/requests/$sick")['data']['request'];
		self::assertSame(['absent', null], [$read(self::$jefatura)['leaveType'], $read(self::$jefatura)['writtenSignature']]);
		self::assertSame(['sickLeave', 'Rojas Díaz'], [$read($person)['leaveType'], $read($person)['writtenSignature']['surnames']]);
	}

	public function testASickLeaveOverARegisteredAnnualLeaveReturnsNoDayAndSaysSoByTheEstablishmentRule(): void {
		$person = self::person();
		self::completes(self::$officer, $person, ['jefatura' => self::$jefatura]);
		$leave = self::approved(self::$jefatura, $person, 'annualLeave', self::march(1, 0), self::march(1, 4));
		$folio = self::ocs(self::$officer, 'POST', self::API . "/requests/$leave/registration")['data']['request']['folio'];

		$recorded = self::recordsSickLeave(self::$officer, ['uid' => $person, 'from' => self::march(1, 2), 'to' => self::march(2, 0)]);

		self::assertSame(201, $recorded['status'], json_encode($recorded['data']));
		$sick = $recorded['data']['request'];
		$monday = (int)substr(self::march(1, 0), 8);
		self::assertSame(sprintf('No devuelve días del feriado legal registrado (folio %d, del %d al %d de marzo de %d): regla del establecimiento «Una licencia médica no suspende el feriado legal».',
			$folio, $monday, $monday + 4, self::$year), self::trail($sick)[0]['note']);
		$rule = array_column($sick['ruleVersions'], null, 'rule')['sickLeaveAnnualLeave'] ?? null;
		self::assertSame(['Una licencia médica no suspende el feriado legal', true], [$rule['title'] ?? null, $rule['establishmentRule'] ?? null]);
		self::assertSame([[-5, $leave]], array_map(static fn (array $use): array => [$use['quantity'], $use['request']], self::movements($person, 'kind', 'use')));
		self::assertSame([10, 10], array_values(array_intersect_key(self::balance($person, 'annualLeave'), ['balance' => 0, 'available' => 0])), 'no day comes back');
	}

	/**
	 * A complete record under the Estatuto APS with more than a year of service, so this year's
	 * Annual leave (15) and Administrative days (6) are granted; $jefatura decides its Requests.
	 *
	 * @param array<string, mixed> $change
	 */
	private static function completed(?string $jefatura, array $change = []): string {
		$uid = self::person();
		self::completes(self::$officer, $uid, ['jefatura' => $jefatura] + $change);
		return $uid;
	}

	/** @return list<array<string, mixed>> «Mis solicitudes»: the person's own Requests, newest first */
	private static function mine(string $person): array {
		return self::ocs($person, 'GET', self::API . '/requests')['data']['requests'];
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
	 * A Request whose dates have not started on any day this suite runs: the person gets next
	 * year's grants, as `occ recursos_humanos:grants` writes them on 1 January, and asks for the
	 * first week of next March, which self::$jefatura approves.
	 *
	 * @return array{int, string, string} its id, first and last day
	 */
	private static function approvedAhead(string $person, string $leaveType): array {
		$next = self::$year + 1;
		self::occ('recursos_humanos:grants', "--date=$next-01-01");
		$from = self::march(1, 0, $next);
		$to = self::march(1, 4, $next);
		return [self::approved(self::$jefatura, $person, $leaveType, $from, $to), $from, $to];
	}

	/** @return array{balance: int|float, inFlight: int|float, available: int|float} the person's Balance and Available in the year of $from, as «Nueva solicitud» shows them */
	private static function availableIn(string $person, string $leaveType, string $from, string $to): array {
		$preview = self::previews($person, ['from' => $from, 'to' => $to, 'leaveType' => $leaveType]);
		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		return array_intersect_key($preview['data']['available'][0], ['balance' => 0, 'inFlight' => 0, 'available' => 0]);
	}
}
