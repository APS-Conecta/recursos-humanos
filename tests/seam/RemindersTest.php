<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use OCA\RecursosHumanos\BackgroundJob\Reminders;

/**
 * The Reminders of waiting Requests (recursos-humanos#121): one to the decider of a Request
 * undecided for 2 working days, one to the HR officers for a Request waiting 2 working days to be
 * Registered, through occ for explicit days counted from today.
 */
class RemindersTest extends SeamTestCase {
	private string $officer;
	private string $director;

	/** Leaves 25 Requests waiting, as other tests of the suite do: as many as the notifications Nextcloud lists. */
	public static function setUpBeforeClass(): void {
		$person = self::person();
		$director = self::person();
		self::joins($director, 'role-director-cesfam');
		for ([$day, $count] = [self::today(), 0]; $count < 25; $day = self::dayAfter($day), $count++) {
			$asked = self::asks($person, 'unpaidLeave', $day, $day);
			self::assertSame(201, $asked['status'], json_encode($asked['data']));
		}
		self::deletes($director);
	}

	protected function setUp(): void {
		$this->officer = $this->inCargo('role-recursos-humanos');
		$this->director = $this->inCargo('role-director-cesfam');
		self::completes($this->officer, $this->director);
		// The Requests left waiting before this test are reminded of here: Nextcloud lists a person's 25 newest
		// notifications, so their Reminders would hide this test's own.
		self::remindsOn($this->workingDay(2));
	}

	public function testTheDeciderIsRemindedOnceOnTheSecondWorkingDayAndTheDecisionClearsIt(): void {
		[$person, $name] = $this->named();
		$id = $this->asked($person);
		$withdrawn = $this->asked($person, 1);

		self::remindsOn($this->workingDay(1));
		self::assertSame(["$name pide días administrativos"], self::subjects($this->director, $id), 'one working day is not yet 2');

		$second = $this->workingDay(2);
		self::remindsOn($second);
		self::remindsOn($second);
		self::remindsOn($this->workingDay(5));
		self::assertSame(["Recuerda: $name espera tu decisión", "$name pide días administrativos"], self::subjects($this->director, $id), 'one reminder, never a second');
		self::assertStringEndsWith(' Espera tu decisión desde el ' . self::inSpanish(self::today()) . '.', self::notification($this->director, $id)['message']);
		self::assertStringEndsWith('#por-decidir', self::notification($this->director, $id)['link']);
		self::assertSame([], self::subjects($this->officer, $id), 'nothing to register yet');

		self::assertSame(201, self::ocs($this->director, 'POST', self::APP . "/requests/$id/approval")['status']);
		self::assertSame([], self::subjects($this->director, $id), 'the decision clears the reminder');
		self::assertSame(201, self::ocs($person, 'POST', self::APP . "/requests/$withdrawn/withdrawal")['status']);
		self::assertSame(["$name desistió de su solicitud"], self::subjects($this->director, $withdrawn), 'the Withdraw clears the reminder');
	}

	public function testHrIsRemindedOnceOfAnApprovedRequestAndNotOfOneRegisteredFirst(): void {
		[$person, $name] = $this->named();
		$waiting = $this->asked($person);
		$registered = $this->asked($person, 1);
		foreach ([$waiting, $registered] as $id) {
			self::assertSame(201, self::ocs($this->director, 'POST', self::APP . "/requests/$id/approval")['status']);
		}
		self::assertSame(201, self::ocs($this->officer, 'POST', self::APP . "/requests/$registered/registration")['status']);

		self::remindsOn($this->workingDay(1));
		self::assertSame([], self::subjects($this->officer, $waiting));
		self::remindsOn($this->workingDay(2));
		self::remindsOn($this->workingDay(3));
		self::assertSame(["Recuerda registrar la solicitud de $name"], self::subjects($this->officer, $waiting));
		self::assertStringEndsWith(' Espera su registro desde el ' . self::inSpanish(self::today()) . '.', self::notification($this->officer, $waiting)['message']);
		self::assertStringEndsWith('#por-registrar', self::notification($this->officer, $waiting)['link']);
		self::assertSame([], self::subjects($this->officer, $registered));

		self::assertSame(201, self::ocs($this->officer, 'POST', self::APP . "/requests/$waiting/registration")['status']);
		self::assertSame([], self::subjects($this->officer, $waiting), 'the registration clears the reminder');
	}

	public function testTheDirectorsOwnRequestRemindsHrAndAWithdrawClearsIt(): void {
		$id = $this->asked($this->director);
		self::assertCount(1, self::subjects($this->officer, $id), 'the ask to register it with its outside document');

		self::remindsOn($this->workingDay(2));
		self::assertCount(2, self::subjects($this->officer, $id));
		self::assertStringStartsWith('Recuerda registrar la solicitud de ', self::subjects($this->officer, $id)[0]);

		self::assertSame(201, self::ocs($this->director, 'POST', self::APP . "/requests/$id/withdrawal")['status']);
		self::assertCount(1, self::subjects($this->officer, $id), 'the Withdraw clears the reminder');
	}

	public function testNothingIsMarkedWhileNobodyCanReceiveTheReminder(): void {
		$id = $this->asked(self::staff($this->officer));
		self::assertSame(201, self::ocs($this->director, 'POST', self::APP . "/requests/$id/approval")['status']);
		self::occ('group:removeuser', 'role-recursos-humanos', $this->officer);

		self::remindsOn($this->workingDay(2));
		self::joins($this->officer, 'role-recursos-humanos');
		self::assertSame([], self::subjects($this->officer, $id));

		self::remindsOn($this->workingDay(2));
		self::assertCount(1, self::subjects($this->officer, $id));
	}

	public function testACancellationLeavesNothingToRegisterTheRequestByOnceConfirmed(): void {
		$person = self::staff($this->officer);
		$next = self::thisYear() + 1;
		$confirmed = self::approved($this->director, $person, 'annualLeave', self::march(1, 0, $next), self::march(1, 4, $next));
		$reminded = self::approved($this->director, $person, 'annualLeave', self::march(2, 0, $next), self::march(2, 4, $next));
		$this->confirmsCancellation($person, $confirmed);

		self::remindsOn($this->workingDay(2));

		self::assertSame([], self::subjects($this->officer, $confirmed));
		self::assertCount(1, self::subjects($this->officer, $reminded));
		$this->confirmsCancellation($person, $reminded);
		self::assertSame(201, self::ocs($this->officer, 'POST', self::APP . "/requests/$reminded/cancellation/registration")['status']);
		self::assertSame([], self::subjects($this->officer, $reminded), 'the registered Cancellation clears the reminder');
	}

	public function testWeekendsAndPublicHolidaysDoNotCount(): void {
		$person = self::staff($this->officer);
		$id = $this->asked($person);
		// Every working day up to the Monday after next Saturday becomes a holiday: a weekend and holidays lie ahead.
		$monday = (new \DateTimeImmutable(self::today()))->modify('next saturday')->modify('+2 day')->format('Y-m-d');
		$added = [];
		try {
			for ($day = self::dayAfter(self::today()); $day <= $monday; $day = self::dayAfter($day)) {
				if ($this->works($day)) {
					$holiday = self::ocs($this->officer, 'POST', self::HOLIDAYS, ['date' => $day, 'name' => 'Fiesta costumbrista', 'scope' => 'local']);
					self::assertSame(201, $holiday['status'], json_encode($holiday['data']));
					$added[] = $holiday['data']['holiday']['id'];
				}
			}

			self::remindsOn($this->workingDay(1));
			self::assertCount(1, self::subjects($this->director, $id), 'the weekend and the holidays before it count nothing');
			self::remindsOn($this->workingDay(2));
			self::assertCount(2, self::subjects($this->director, $id));
		} finally {
			foreach ($added as $holiday) {
				self::ocs($this->officer, 'POST', self::HOLIDAYS . "/$holiday/removal");
			}
		}
	}

	public function testTheHourlyJobRemindsNobodyOfARequestAskedToday(): void {
		$id = $this->asked(self::staff($this->officer));

		self::occ('background-job:execute', self::job(Reminders::class), '--force-execute');

		self::assertCount(1, self::subjects($this->director, $id));
	}

	/** @return array{string, string} a person with a record, without a Jefatura, and the display name their account has */
	private function named(): array {
		$person = self::staff($this->officer);
		$name = 'Persona ' . bin2hex(random_bytes(4));
		self::occ('user:setting', $person, 'settings', 'display_name', $name);
		return [$person, $name];
	}

	/** An Administrative day in March the person asks; its id. */
	private function asked(string $person, int $offset = 0): int {
		$answer = self::asks($person, 'administrativeDay', self::march(1, $offset), self::march(1, $offset));
		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		return $answer['data']['request']['id'];
	}

	/** The person asks for the Request's Cancellation and the Director confirms it. */
	private function confirmsCancellation(string $person, int $id): void {
		self::assertSame(201, self::ocs($person, 'POST', self::APP . "/requests/$id/cancellation")['status']);
		self::assertSame(201, self::ocs($this->director, 'POST', self::APP . "/requests/$id/cancellation/confirmation")['status']);
	}

	private static function remindsOn(string $day): void {
		self::occ('recursos_humanos:reminders', "--date=$day");
	}

	/** @return list<string> the subjects of the person's notifications about the Request, newest first */
	private static function subjects(string $person, int $request): array {
		return array_column(self::notifications($person, $request), 'subject');
	}

	private static function dayAfter(string $day): string {
		return (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
	}

	/** Whether $day is a working day, by its weekday and the year's list of Public holidays. */
	private function works(string $day): bool {
		return (int)(new \DateTimeImmutable($day))->format('N') < 6
			&& !in_array($day, array_column(self::holidays($this->officer, (int)substr($day, 0, 4))['holidays'], 'date'), true);
	}

	/** The $count-th working day after today. */
	private function workingDay(int $count): string {
		for ($day = self::today(); $count > 0;) {
			$day = self::dayAfter($day);
			$count -= $this->works($day) ? 1 : 0;
		}
		return $day;
	}
}
