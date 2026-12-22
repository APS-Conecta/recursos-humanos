<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * The «Mis días» Dashboard widget (recursos-humanos#90), through the Dashboard's widget-items API:
 * a staff member reads their next Registered absence, this year's Available days of each of their
 * own Leave types, in «Mis días»'s order, then their later Registered absences; without a record,
 * the widget's empty text; nothing of anyone else's.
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
		$rut = self::completes(self::$officer, $staff, ['jefatura' => $jefatura]);
		$otherRut = self::completes(self::$officer, self::person());
		$yesterday = date('Y-m-d', strtotime(self::today() . ' -1 day'));
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['rut' => $rut, 'from' => $yesterday, 'to' => $yesterday])['status']);
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['rut' => $otherRut, 'from' => self::today(), 'to' => self::today()])['status']);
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

	public function testWithoutARecordTheWidgetShowsItsEmptyText(): void {
		$widget = self::widget(self::person());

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
