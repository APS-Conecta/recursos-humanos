<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * «Mi equipo» (recursos-humanos#14): a Jefatura, or a Stand-in while their range runs, reads their
 * people with this year's Balances and Available days, the Requests waiting for a decision and
 * the next absences, and opens each one's record with its Movements; nobody else's people appear.
 * A card in «Por decidir» lists the teammates away on overlapping dates, and the Request's decider
 * alone reads «También ausentes esos días» (recursos-humanos#122). A Sick leave reads
 * «Ausente» in both.
 */
class TeamTest extends SeamTestCase {
	private const API = '/apps/recursos_humanos/api/v1';

	private static string $officer;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		$recorded = self::ocs(self::$officer, 'POST', self::API . '/settings/delegation', ['number' => '14', 'date' => self::thisYear() . '-01-01']);
		self::assertSame(201, $recorded['status'], json_encode($recorded['data']));
	}

	public function testMiEquipoListsOnlyTheJefaturasOwnPeopleWithTheirDaysPendingRequestsAndNextAbsences(): void {
		$jefatura = self::person();
		self::completes(self::$officer, $jefatura);
		$asking = self::person();
		self::completes(self::$officer, $asking, ['jefatura' => $jefatura]);
		$away = self::person();
		self::completes(self::$officer, $away, ['jefatura' => $jefatura]);
		$other = self::person();
		self::completes(self::$officer, $other);
		$theirs = self::person();
		self::completes(self::$officer, $theirs, ['jefatura' => $other]);
		$pending = self::asks($asking, 'administrativeDay', self::march(1, 0), self::march(1, 0))['data']['request']['id'];
		$yesterday = date('Y-m-d', strtotime(self::today() . ' -1 day'));
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $away, 'from' => $yesterday, 'to' => $yesterday])['status']);
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $away, 'from' => self::today(), 'to' => self::today()])['status']);

		$team = self::team($jefatura);

		$expected = [$asking, $away];
		sort($expected);
		self::assertSame($expected, array_column($team, 'uid'), 'only the Jefatura\'s own people, by name');
		$member = array_column($team, null, 'uid');
		$balances = array_column($member[$asking]['days']['balances'], null, 'leaveType');
		self::assertSame(self::balance($asking, 'administrativeDay'), $balances['administrativeDay'], 'the Saldo and Disponible the person reads in «Mis días»');
		self::assertSame(self::balance($asking, 'annualLeave'), $balances['annualLeave']);
		self::assertSame($balances['administrativeDay']['balance'] - 1, $balances['administrativeDay']['available'], 'the pending day comes off Available');
		self::assertSame([$pending], array_column($member[$asking]['pending'], 'id'));
		self::assertSame([], $member[$asking]['absences']);
		self::assertSame([['absent', 'Ausente', self::today(), self::today()]], self::lines($member[$away]['absences']),
			'the next absences, from today on: a Sick leave is «Ausente»');
		self::assertStringNotContainsString('sickLeave', json_encode($team));

		self::assertSame([$theirs], array_column(self::team($other), 'uid'));
		self::assertSame([], self::team($asking), 'someone who is nobody\'s Jefatura has no team');
		$record = self::ocs($jefatura, 'GET', self::API . "/people/$asking");
		self::assertSame(200, $record['status'], json_encode($record['data']));
		self::assertNotSame([], $record['data']['person']['movements'], 'a row opens the person\'s record with its Movements');
		self::assertSame(404, self::ocs($jefatura, 'GET', self::API . "/people/$theirs")['status'], 'another Jefatura\'s person stays closed');
	}

	public function testAnActiveStandInSeesTheJefaturasPeopleAndOneWhoseRangeHasNotStartedDoesNot(): void {
		$jefatura = self::person();
		self::completes(self::$officer, $jefatura);
		$person = self::person();
		self::completes(self::$officer, $person, ['jefatura' => $jefatura]);
		$standIn = self::person();
		self::completes(self::$officer, $standIn, ['jefatura' => $jefatura]);
		$later = self::person();
		self::completes(self::$officer, $later);
		$tomorrow = date('Y-m-d', strtotime(self::today() . ' +1 day'));
		self::assertSame(201, self::names(self::$officer, $jefatura, ['standIn' => $standIn, 'from' => self::today(), 'to' => $tomorrow])['status']);
		self::assertSame(201, self::names(self::$officer, $jefatura, ['standIn' => $later, 'from' => $tomorrow, 'to' => $tomorrow])['status']);

		self::assertSame([$person], array_column(self::team($standIn), 'uid'), 'the Jefatura\'s people, the Stand-in left out');
		self::assertSame(200, self::ocs($standIn, 'GET', self::API . "/people/$person")['status']);
		self::assertSame([], self::team($later), 'a range that has not started gives no team');
		self::assertSame(404, self::ocs($later, 'GET', self::API . "/people/$person")['status']);
		$expected = [$person, $standIn];
		sort($expected);
		self::assertSame($expected, array_column(self::team($jefatura), 'uid'), 'the Jefatura keeps their team while a Stand-in runs');
	}

	public function testADecisionCardListsTheTeammatesAwayOnOverlappingDatesWithASickLeaveAsAusente(): void {
		$jefatura = self::person();
		self::completes(self::$officer, $jefatura);
		[$asking, $approved, $sick, $later, $waiting] = [self::person(), self::person(), self::person(), self::person(), self::person()];
		foreach ([$asking, $approved, $later, $waiting] as $uid) {
			self::completes(self::$officer, $uid, ['jefatura' => $jefatura]);
		}
		self::completes(self::$officer, $sick, ['jefatura' => $jefatura]);
		[$informing, $acknowledged] = [self::person(), self::person()];
		foreach ([$informing, $acknowledged] as $uid) {
			self::completes(self::$officer, $uid, ['jefatura' => $jefatura, 'regime' => 'honorarios']);
		}
		$other = self::person();
		self::completes(self::$officer, $other);
		$elsewhere = self::person();
		self::completes(self::$officer, $elsewhere, ['jefatura' => $other]);
		$day = self::march(1, 0);
		self::approved($jefatura, $approved, 'administrativeDay', $day, $day);
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $sick, 'from' => $day, 'to' => self::march(1, 1)])['status']);
		self::assertSame(201, self::asks($informing, 'absenceNotice', $day, $day)['status']);
		$notice = self::asks($acknowledged, 'absenceNotice', $day, $day)['data']['request']['id'];
		self::assertSame(201, self::ocs($jefatura, 'POST', self::API . "/requests/$notice/acknowledgement")['status']);
		self::approved($jefatura, $later, 'administrativeDay', self::march(1, 2), self::march(1, 2));
		self::approved($other, $elsewhere, 'administrativeDay', $day, $day);
		self::assertSame(201, self::asks($waiting, 'administrativeDay', $day, $day)['status']);
		$registered = self::person();
		self::completes(self::$officer, $registered, ['jefatura' => $jefatura]);
		self::approvedAndRegistered(self::$officer, $jefatura, $registered, 'administrativeDay', $day, $day);
		$id = self::asks($asking, 'administrativeDay', $day, $day)['data']['request']['id'];

		$decisions = self::ocs($jefatura, 'GET', self::API . '/decisions')['data'];

		$note = array_values(array_filter($decisions['away'], static fn (array $line): bool => $line['request'] === $id));
		self::assertSame([[$approved, 'administrativeDay', $day, $day], [$sick, 'absent', $day, self::march(1, 1)],
			[$informing, 'absenceNotice', $day, $day], [$acknowledged, 'absenceNotice', $day, $day], [$registered, 'administrativeDay', $day, $day]],
			array_map(static fn (array $line): array => [$line['absence']['person']['uid'], $line['absence']['leaveType'], $line['absence']['from'], $line['absence']['to']], $note),
			'approved or Registered teammates and informed or acknowledged Absence notices on those dates, soonest first: not a pending one, a later one or another team');
		self::assertSame('Ausente', $note[1]['absence']['leaveTypeTitle']);
		self::assertStringNotContainsString('sickLeave', json_encode($decisions['away']));

		// «También ausentes esos días», which the Request's decider alone reads.
		$expected = [[$approved, 'administrativeDay', 'approved'], [$sick, 'absent', 'registered'], [$acknowledged, 'absenceNotice', 'acknowledged'],
			[$waiting, 'administrativeDay', 'pending'], [$registered, 'administrativeDay', 'registered']];
		$overlap = self::overlap($jefatura, $id);
		self::assertSame($expected, self::peers($overlap),
			'the peers\' absences on its days, soonest first, the waiting one marked: no unacknowledged notice, later day, other Jefatura or own Request');
		self::assertSame('Ausente', $overlap[1]['leaveTypeTitle']);
		$card = array_column(self::ocs($jefatura, 'GET', self::API . '/decisions')['data']['requests'], 'overlap', 'id')[$id];
		self::assertSame($overlap, $card, 'the card in «Por decidir» carries the same list');
		self::assertNull(self::overlap($asking, $id), 'the person reads no list');
		self::assertNull(self::overlap(self::$officer, $id), 'nor does HR, who does not decide it');

		$lastDay = self::thisYear() . '-12-31';
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $later, 'from' => $lastDay, 'to' => $lastDay])['status']);
		$accumulation = self::sendsAccumulation($asking)['data']['request']['id'];
		self::assertSame([], self::overlap($jefatura, $accumulation), 'an Accumulation has no day anyone could be away on');

		self::joins($jefatura, 'role-recursos-humanos');
		$asHr = self::overlap($jefatura, $id);
		self::assertSame($expected, self::peers($asHr), 'a decider who is also an HR officer reads the Sick leave as «Ausente» too');
		self::assertStringNotContainsString('sickLeave', json_encode($asHr));

		$standIn = self::person();
		self::completes(self::$officer, $standIn);
		self::assertSame(201, self::names(self::$officer, $jefatura, ['standIn' => $standIn, 'from' => self::today(), 'to' => self::today()])['status']);
		self::assertSame($expected, self::peers(self::overlap($standIn, $id)), 'the running Stand-in decides it, so reads the list');
		self::assertNull(self::overlap($jefatura, $id), 'and the Jefatura, who still reads the Request, reads none');
	}

	public function testThePeersOfAPersonWithoutAJefaturaAreTheOthersWithoutOne(): void {
		$director = $this->inCargo('role-director-cesfam');
		$jefatura = self::staff(self::$officer);
		[$asking, $peer] = [self::staff(self::$officer), self::staff(self::$officer)];
		$led = self::person();
		self::completes(self::$officer, $led, ['jefatura' => $jefatura]);
		$day = self::march(1, 3);
		self::assertSame(201, self::asks($peer, 'administrativeDay', $day, $day)['status']);
		$withdrew = self::staff(self::$officer);
		$withdrawn = self::asks($withdrew, 'administrativeDay', $day, $day)['data']['request']['id'];
		self::assertSame(201, self::ocs($withdrew, 'POST', self::API . "/requests/$withdrawn/withdrawal")['status']);
		self::assertSame(201, self::asks($led, 'administrativeDay', $day, $day)['status']);
		$id = self::asks($asking, 'administrativeDay', $day, $day)['data']['request']['id'];

		$absent = array_column(array_column(self::overlap($director, $id), 'person'), 'uid');

		// Other tests' people without a Jefatura may be away that day too.
		self::assertContains($peer, $absent);
		self::assertNotContains($led, $absent);
		self::assertNotContains($asking, $absent);
		self::assertNotContains($withdrew, $absent);
		self::assertNotContains($id, array_column(self::ocs($director, 'GET', self::API . '/decisions')['data']['away'], 'request'),
			'without a Jefatura there is no team to list in `away`');
	}

	/** @return list<array<string, mixed>>|null «También ausentes esos días» as $viewer reads it on the Request; null when it carries none */
	private static function overlap(string $viewer, int $id): ?array {
		$answer = self::ocs($viewer, 'GET', self::API . "/requests/$id");
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['request']['overlap'] ?? null;
	}

	/**
	 * @param list<array<string, mixed>>|null $overlap
	 * @return list<array{string, string, string}> each one's account, Leave type and state
	 */
	private static function peers(?array $overlap): array {
		return array_map(static fn (array $line): array => [$line['person']['uid'], $line['leaveType'], $line['state']], $overlap ?? []);
	}

	/** @return list<array<string, mixed>> «Mi equipo» as $viewer reads it */
	private static function team(string $viewer): array {
		$answer = self::ocs($viewer, 'GET', self::API . '/team');
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['people'];
	}

	/**
	 * @param list<array<string, mixed>> $absences
	 * @return list<array{string, string, string, string}> each one's Leave type, its title and its dates
	 */
	private static function lines(array $absences): array {
		return array_map(static fn (array $absence): array => [$absence['leaveType'], $absence['leaveTypeTitle'], $absence['from'], $absence['to']], $absences);
	}
}
