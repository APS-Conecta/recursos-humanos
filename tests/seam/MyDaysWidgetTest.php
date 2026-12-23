<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * The «Mis días» Dashboard widget (recursos-humanos#90), through the Dashboard's widget-items API:
 * a staff member reads their next coming absence (a Registered one, or an acknowledged Absence
 * notice, recursos-humanos#106), this year's Available days of each of their own Leave types, in
 * «Mis días»'s order, then their later coming absences; without a record,
 * the widget's empty text; nothing of anyone else's. A Jefatura reads first the Requests waiting
 * for their decision and who in their team is absent today, by dates only (recursos-humanos#91).
 * Its «Pedir días» button links to the request form (recursos-humanos#125).
 */
class MyDaysWidgetTest extends SeamTestCase {
	private const WIDGET = 'recursos_humanos-mis-dias';

	private static string $officer;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		$recorded = self::ocs(self::$officer, 'POST', self::APP . '/settings/delegation', ['number' => '14', 'date' => self::thisYear() . '-01-01']);
		self::assertSame(201, $recorded['status'], json_encode($recorded['data']));
	}

	public function testAStaffMemberReadsTheAvailableDaysOfEachOfTheirOwnLeaveTypes(): void {
		$staff = self::staff(self::$officer);
		$jefatura = self::staff(self::$officer);
		$other = self::person();
		self::completes(self::$officer, $other, ['jefatura' => $jefatura]);
		self::assertSame(201, self::asks($other, 'administrativeDay', self::march(1, 0), self::march(1, 0))['status']);

		$items = self::widget($staff)['items'];

		$balances = self::ocs($staff, 'GET', self::APP . '/me')['data']['person']['days']['balances'];
		self::assertSame(array_column($balances, 'leaveTypeTitle'), array_column($items, 'title'), 'one item per Leave type, as «Mis días» lists them');
		$subtitles = array_column($items, 'subtitle', 'sinceId');
		self::assertSame('Disponible: 15 de 15 días hábiles', $subtitles['annualLeave']);
		self::assertSame('Disponible: 6 de 6 días hábiles', $subtitles['administrativeDay'], 'another person\'s pending day is not this one\'s');
		self::assertStringEndsWith('/apps/recursos_humanos/#mis-dias', $items[0]['link']);
		self::assertSame('Disponible: 5 de 6 días hábiles', array_column(self::widget($other)['items'], 'subtitle', 'sinceId')['administrativeDay'],
			'the pending day comes off its own person\'s Available');
	}

	public function testOnlyTheViewersOwnRegisteredAbsencesFromTodayOnShowTheNextOneFirst(): void {
		$jefatura = self::staff(self::$officer);
		$staff = self::person();
		self::completes(self::$officer, $staff, ['jefatura' => $jefatura]);
		$otherAccount = self::completes(self::$officer, self::person());
		$yesterday = date('Y-m-d', strtotime(self::today() . ' -1 day'));
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $staff, 'from' => $yesterday, 'to' => $yesterday])['status']);
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $otherAccount, 'from' => self::today(), 'to' => self::today()])['status']);
		$id = self::approved($jefatura, $staff, 'unpaidLeave', self::today(), self::today());

		self::assertSame([], self::absences(self::widget($staff)['items']),
			'an approved Request waits for HR, yesterday\'s Sick leave has passed, and another person\'s is theirs');

		self::assertSame(201, self::ocs(self::$officer, 'POST', self::APP . "/requests/$id/registration")['status']);
		$items = self::widget($staff)['items'];

		self::assertSame(["request-$id"], array_column(self::absences($items), 'sinceId'), 'the Registered one, only the viewer\'s own');
		self::assertSame("request-$id", $items[0]['sinceId'], 'the next absence leads, before the Available days');
		self::assertSame('Ausencia', $items[0]['title']);
		self::assertStringStartsWith(sprintf('El %d de ', (int)substr(self::today(), 8, 2)), $items[0]['subtitle']);
		self::assertStringEndsWith(' · Sin goce de remuneraciones', $items[0]['subtitle']);
		self::assertStringEndsWith('/apps/recursos_humanos/#mis-solicitudes', $items[0]['link']);
		self::assertStringEndsWith('/recursos_humanos/img/app-dark.svg', $items[0]['iconUrl']);
	}

	public function testAnAcknowledgedAbsenceNoticeFromTodayOnIsAComingAbsenceAndAnInformedOneIsNot(): void {
		$jefatura = self::staff(self::$officer);
		$person = self::completes(self::$officer, self::person(), ['jefatura' => $jefatura, 'regime' => 'honorarios']);
		$yesterday = date('Y-m-d', strtotime(self::today() . ' -1 day'));
		$nextYear = self::march(1, 0, self::thisYear() + 1);
		$notices = [];
		foreach (['past' => $yesterday, 'today' => self::today(), 'informed' => $nextYear] as $which => $day) {
			$informed = self::asks($person, 'absenceNotice', $day, $day);
			self::assertSame(201, $informed['status'], json_encode($informed['data']));
			$notices[$which] = $informed['data']['request']['id'];
		}
		foreach (['past', 'today'] as $which) {
			self::assertSame(201, self::ocs($jefatura, 'POST', self::APP . "/requests/{$notices[$which]}/acknowledgement")['status']);
		}

		$absences = self::absences(self::widget($person)['items']);

		self::assertSame(["request-{$notices['today']}"], array_column($absences, 'sinceId'),
			'the acknowledged notice from today on, not the passed one, nor the one still informed');
		self::assertSame('Ausencia', $absences[0]['title']);
		self::assertStringEndsWith(' · Aviso de ausencia', $absences[0]['subtitle']);
	}

	public function testAJefaturaReadsTheRequestsWaitingForThemAndWhoInTheirTeamIsAbsentTodayAndAStaffMemberNeither(): void {
		$jefatura = self::person();
		self::completes(self::$officer, $jefatura);
		$asking = self::person();
		self::completes(self::$officer, $asking, ['jefatura' => $jefatura]);
		$awayAccount = self::completes(self::$officer, self::person(), ['jefatura' => $jefatura]);
		$laterAccount = self::completes(self::$officer, self::person(), ['jefatura' => $jefatura]);
		$waiting = self::asks($asking, 'administrativeDay', self::march(1, 0), self::march(1, 0))['data']['request']['id'];
		$sick = self::recordsSickLeave(self::$officer, ['uid' => $awayAccount, 'from' => self::today(), 'to' => self::today()]);
		self::assertSame(201, $sick['status']);
		$nextYear = self::march(1, 0, self::thisYear() + 1);
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $laterAccount, 'from' => $nextYear, 'to' => $nextYear])['status']);
		$away = 'away-' . $sick['data']['request']['id'];

		$items = self::widget($jefatura)['items'];

		self::assertSame(["decision-$waiting", $away], array_column(array_slice($items, 0, 2), 'sinceId'),
			'the Request waiting for them, then the teammate absent today, before their own');
		self::assertSame([$away], array_values(array_filter(array_column($items, 'sinceId'), static fn (string $id): bool => str_starts_with($id, 'away-'))),
			'a teammate whose absence starts later is not absent today');
		self::assertStringStartsWith('Por decidir: ', $items[0]['title']);
		self::assertStringStartsWith('Días administrativos · ', $items[0]['subtitle']);
		self::assertStringEndsWith('/apps/recursos_humanos/#por-decidir', $items[0]['link']);
		self::assertStringStartsWith('Ausente hoy: ', $items[1]['title']);
		self::assertStringStartsWith(sprintf('El %d de ', (int)substr(self::today(), 8, 2)), $items[1]['subtitle'], 'its dates only');
		self::assertStringEndsWith('/apps/recursos_humanos/#mi-equipo', $items[1]['link']);
		self::assertStringNotContainsString('Licencia médica', json_encode($items, JSON_UNESCAPED_UNICODE), 'a teammate\'s Sick leave never shows by its name');
		$theirs = array_filter(array_column(self::widget($asking)['items'], 'sinceId'), static fn (string $id): bool => preg_match('/^(decision|away)-/', $id) === 1);
		self::assertSame([], $theirs, 'a staff member decides nothing and leads nobody');

		$standIn = self::person();
		self::completes(self::$officer, $standIn);
		self::assertSame(201, self::names(self::$officer, $jefatura, ['standIn' => $standIn, 'from' => self::today(), 'to' => self::today()])['status']);
		self::assertSame(["decision-$waiting", $away], array_column(array_slice(self::widget($standIn)['items'], 0, 2), 'sinceId'),
			'a Stand-in, while their range runs, decides for the Jefatura and sees their team');
	}

	public function testTheWidgetOffersPedirDiasWhoseLinkOpensTheRequestForm(): void {
		$answer = self::ocs(self::staff(self::$officer), 'GET', '/apps/dashboard/api/v1/widgets');

		$buttons = $answer['data'][self::WIDGET]['buttons'];

		self::assertSame([['new', 'Pedir días']], array_map(static fn (array $button): array => [$button['type'], $button['text']], $buttons));
		self::assertStringEndsWith('/apps/recursos_humanos/#pedir-dias', $buttons[0]['link']);
	}

	public function testWithoutARecordTheWidgetShowsItsEmptyText(): void {
		$widget = self::widget(self::withoutRecord(1)[0]);

		self::assertSame([], $widget['items']);
		self::assertSame('No tienes saldos ni próximas ausencias.', $widget['emptyContentMessage']);
	}

	/**
	 * @param list<array<string, mixed>> $items
	 * @return list<array<string, mixed>> the items that are absences
	 */
	private static function absences(array $items): array {
		return array_values(array_filter($items, static fn (array $item): bool => str_starts_with($item['sinceId'], 'request-')));
	}

	/**
	 * Other tests add Local leave types to the instance, so a record may hold more of them than the
	 * Dashboard's default of 7 items.
	 *
	 * @return array{items: list<array<string, mixed>>, emptyContentMessage: string} what the widget shows $person, up to 30 items
	 */
	private static function widget(string $person): array {
		$answer = self::ocs($person, 'GET', '/apps/dashboard/api/v2/widget-items?limit=30&widgets%5B%5D=' . self::WIDGET);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data'][self::WIDGET];
	}
}
