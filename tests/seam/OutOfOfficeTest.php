<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use DateTimeImmutable;
use OCA\RecursosHumanos\BackgroundJob\OutOfOffice;

/**
 * The Out-of-office of absences (recursos-humanos#123), read through Nextcloud's own out-of-office
 * API, as the absences reach it: at once where the app changes them, and by
 * `occ recursos_humanos:out-of-office` or the hourly job otherwise.
 */
class OutOfOfficeTest extends SeamTestCase {
	private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

	private static string $officer;
	private static string $director;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		self::$director = self::person();
		self::joins(self::$director, 'role-director-cesfam');
	}

	public function testAnApprovedAbsenceReadsAusenteOnItsDaysAndAWaitingOneAndTheReasonNever(): void {
		$person = self::staff(self::$officer);
		$day = self::march(1, 0);
		$asked = self::asks($person, 'administrativeDay', $day, $day)['data']['request']['id'];
		self::syncs($day);
		self::assertNull(self::outOfOffice($person), 'a Request waiting for its decider sets none');

		self::assertSame(201, self::ocs(self::$director, 'POST', self::APP . "/requests/$asked/approval")['status']);
		self::syncs($day);

		self::assertSame(self::reads($day, $day), self::outOfOffice($person));
	}

	public function testASickLeaveReadsLikeAnyAbsenceAtOnceAndOnItsDays(): void {
		$person = self::staff(self::$officer);
		[$from, $to] = [self::days(-1), self::days(1)];

		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $person, 'from' => $from, 'to' => $to])['status']);

		self::assertSame(self::reads($from, $to), self::outOfOffice($person));
		$now = self::ocs($person, 'GET', '/apps/dav/api/v1/outOfOffice/' . rawurlencode($person) . '/now');
		self::assertSame([200, 'Ausente'], [$now['status'], $now['data']['shortMessage'] ?? null]);
		self::assertStringNotContainsStringIgnoringCase('licencia', json_encode($now['data']), 'never the reason');
	}

	public function testAnAbsentJefaturaNamesItsStandInAsReplacement(): void {
		$jefatura = self::staff(self::$officer);
		$standIn = self::staff(self::$officer);
		self::completes(self::$officer, self::person(), ['jefatura' => $jefatura]);
		$day = self::march(1, 0, self::thisYear() + 1);
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $jefatura, 'from' => $day, 'to' => $day])['status']);
		self::assertSame(self::reads($day, $day), self::outOfOffice($jefatura), 'no Stand-in, no replacement');

		self::assertSame(201, self::names(self::$officer, $jefatura, ['standIn' => $standIn, 'from' => $day, 'to' => $day])['status']);

		self::assertSame(self::reads($day, $day, $standIn), self::outOfOffice($jefatura));
	}

	public function testACancelledAbsenceMovesTheOutOfOfficeToTheNextOneAndThenClearsIt(): void {
		$person = self::staff(self::$officer);
		$next = self::thisYear() + 1;
		self::occ('recursos_humanos:grants', "--date=$next-01-01");
		[$first, $second] = [self::march(1, 1, $next), self::march(2, 1, $next)];
		$sooner = self::approved(self::$director, $person, 'administrativeDay', $first, $first);
		$later = self::approved(self::$director, $person, 'administrativeDay', $second, $second);
		self::assertSame(self::reads($first, $first), self::outOfOffice($person), 'on the next absence');

		self::cancels($person, $sooner);
		self::assertSame(self::reads($second, $second), self::outOfOffice($person), 'moved to the absence left');

		self::cancels($person, $later);
		self::assertNull(self::outOfOffice($person), 'cleared');
	}

	public function testAbsencesWithOnlyNonWorkingDaysBetweenThemReadAsOne(): void {
		$person = self::staff(self::$officer);
		$next = self::thisYear() + 1;
		[$thursday, $friday, $monday, $wednesday] = [self::march(1, 3, $next), self::march(1, 4, $next), self::march(2, 0, $next), self::march(2, 2, $next)];
		self::sickOn($person, $thursday, $friday, $monday, $wednesday);

		self::assertSame(self::reads($thursday, $monday), self::outOfOffice($person),
			'the next day and a weekend join, a working Tuesday does not');

		self::syncs($wednesday);
		self::assertSame(self::reads($wednesday, $wednesday), self::outOfOffice($person), 'on the next absence once the span has ended');

		self::syncs(self::march(3, 0, $next));
		self::assertSame(self::reads($wednesday, $wednesday), self::outOfOffice($person), 'one that has ended with none left stays');
	}

	public function testInAYearWithNoPublicHolidayListTwoAbsencesStayApart(): void {
		$person = self::staff(self::$officer);
		$unlisted = self::thisYear() + 3;
		[$friday, $monday] = [self::march(1, 4, $unlisted), self::march(2, 0, $unlisted)];

		self::sickOn($person, $friday, $monday);

		self::assertSame(self::reads($friday, $friday), self::outOfOffice($person));
	}

	public function testAPublicHolidayBetweenTwoAbsencesJoinsThemOnTheHourlyRun(): void {
		$person = self::staff(self::$officer);
		$next = self::thisYear() + 1;
		[$tuesday, $wednesday, $thursday] = [self::weekdayOf('august', 3, 1, $next), self::weekdayOf('august', 3, 2, $next), self::weekdayOf('august', 3, 3, $next)];
		self::sickOn($person, $tuesday, $thursday);
		self::assertSame(self::reads($tuesday, $tuesday), self::outOfOffice($person));
		$added = self::ocs(self::$officer, 'POST', self::APP . '/holidays', ['date' => $wednesday, 'name' => 'Aniversario comunal', 'scope' => 'local']);
		self::assertSame(201, $added['status'], json_encode($added['data']));

		self::occ('background-job:execute', self::job(OutOfOffice::class), '--force-execute');

		self::assertSame(self::reads($tuesday, $thursday), self::outOfOffice($person));
		self::assertStringContainsString('0 out-of-office changed', self::syncs(self::today()), 'a second run changes nothing');
	}

	public function testAnAcknowledgedAbsenceNoticeSetsItAndAnInformedOneDoesNot(): void {
		$person = self::completes(self::$officer, self::person(), ['regime' => 'honorarios']);
		$day = self::march(1, 0, self::thisYear() + 1);
		$id = self::asks($person, 'absenceNotice', $day, $day)['data']['request']['id'];
		self::syncs(self::today());
		self::assertNull(self::outOfOffice($person), 'informed');

		self::assertSame(201, self::ocs(self::$director, 'POST', self::APP . "/requests/$id/acknowledgement")['status']);

		self::assertSame(self::reads($day, $day), self::outOfOffice($person));
	}

	public function testAnOutOfOfficeThePersonSetIsLeftAloneUntilItEnds(): void {
		$person = self::staff(self::$officer);
		$next = self::thisYear() + 1;
		$day = self::march(1, 0, $next);
		$own = self::sets($person, self::days(0), self::days(2));

		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $person, 'from' => $day, 'to' => $day])['status']);
		self::syncs(self::today());

		self::assertSame($own, self::outOfOffice($person), 'left alone while it runs');
		self::syncs(self::days(2));
		self::assertSame($own, self::outOfOffice($person), 'its last day included');

		self::syncs(self::days(3));

		self::assertSame(self::reads($day, $day), self::outOfOffice($person), 'the app\'s once it has ended');

		$changed = self::sets($person, $day, $day);
		self::syncs(self::today());

		self::assertSame($changed, self::outOfOffice($person), 'the app\'s, changed by the person, is theirs');
	}

	public function testCancellingAnAbsenceLeavesThePersonsOwnOutOfOffice(): void {
		$person = self::staff(self::$officer);
		$next = self::thisYear() + 1;
		self::occ('recursos_humanos:grants', "--date=$next-01-01");
		$day = self::march(1, 1, $next);
		$id = self::approved(self::$director, $person, 'administrativeDay', $day, $day);
		$own = self::sets($person, self::days(0), self::days(2));

		self::cancels($person, $id);

		self::assertSame($own, self::outOfOffice($person));
	}

	/** HR records a Sick leave of the person on each of these days, one each. */
	private static function sickOn(string $person, string ...$days): void {
		foreach ($days as $day) {
			self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $person, 'from' => $day, 'to' => $day])['status']);
		}
	}

	/** The person asks for the Cancellation, the Director confirms it and HR registers it. */
	private static function cancels(string $person, int $id): void {
		foreach ([[$person, ''], [self::$director, '/confirmation'], [self::$officer, '/registration']] as [$who, $step]) {
			self::assertSame(201, self::ocs($who, 'POST', self::APP . "/requests/$id/cancellation$step")['status'], $step);
		}
	}

	/** The person sets their own out-of-office, as Nextcloud's settings do; what it reads. */
	private static function sets(string $person, string $from, string $to): array {
		$answer = self::ocs($person, 'POST', '/apps/dav/api/v1/outOfOffice/' . rawurlencode($person),
			['firstDay' => $from, 'lastDay' => $to, 'status' => 'Curso', 'message' => 'Estoy en un curso.']);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return ['firstDay' => $from, 'lastDay' => $to, 'status' => 'Curso', 'message' => 'Estoy en un curso.', 'replacementUserId' => null];
	}

	private static function syncs(string $date): string {
		return self::occ('recursos_humanos:out-of-office', "--date=$date");
	}

	/** $days after the establishment's today. */
	private static function days(int $days): string {
		return (new DateTimeImmutable(self::today()))->modify("$days day")->format('Y-m-d');
	}

	/** @return array<string, mixed> the app's out-of-office from $from to $to */
	private static function reads(string $from, string $to, ?string $replacement = null): array {
		$day = new DateTimeImmutable($to);
		return ['firstDay' => $from, 'lastDay' => $to, 'status' => 'Ausente',
			'message' => sprintf('Ausente hasta el %d de %s de %s.', $day->format('j'), self::MONTHS[(int)$day->format('n') - 1], $day->format('Y')),
			'replacementUserId' => $replacement];
	}

	/** @return array<string, mixed>|null the person's out-of-office as Nextcloud's API answers it, without its id and account */
	private static function outOfOffice(string $person): ?array {
		$answer = self::ocs($person, 'GET', '/apps/dav/api/v1/outOfOffice/' . rawurlencode($person));
		if ($answer['status'] === 404) {
			return null;
		}
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		$read = array_intersect_key($answer['data'], ['firstDay' => 0, 'lastDay' => 0, 'status' => 0, 'message' => 0, 'replacementUserId' => 0]);
		// Nextcloud answers no replacement as an empty string.
		return array_replace($read, ['replacementUserId' => $read['replacementUserId'] ?: null]);
	}
}
