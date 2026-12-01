<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * Events (recursos-humanos#23, story 83): each change of a Request's state and each Movement
 * written is a typed event that Nextcloud's webhooks app forwards, here to the dev compose's sink
 * (compose.dev.yaml), as an outside system receives it. An administrator registers one webhook
 * per event class, as an outside system's operator would. The sink keeps what every run sent, so
 * each test reads only what is about its own Requests.
 */
class EventsTest extends SeamTestCase {
	private const SINK = 'http://sink:8080/';
	private const WEBHOOKS = '/apps/webhook_listeners/api/v1/webhooks';
	private const EVENTS = 'OCA\\RecursosHumanos\\Events\\';
	private const CLASSES = ['RequestSubmitted', 'RequestDecided', 'RequestAcknowledged', 'RequestWithdrawn', 'RequestCancellationAsked',
		'RequestCancellationConfirmed', 'RequestCancellationNotConfirmed', 'RequestRegistered', 'RequestCancellationRegistered',
		'RequestRecounted', 'MovementWritten'];
	private const WEBHOOK_CALL = 'OCA\\WebhookListeners\\BackgroundJobs\\WebhookCall';

	private static string $admin;
	private static string $officer;
	private static string $director;
	private static int $year;
	/** @var list<int> the webhooks this class registered */
	private static array $webhooks = [];

	public static function setUpBeforeClass(): void {
		self::$admin = self::person();
		self::joins(self::$admin, 'admin');
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		self::$director = self::person();
		self::joins(self::$director, 'role-director-cesfam');
		self::$year = self::thisYear();
		// The sink is a container beside the instance, an address Nextcloud's HTTP client refuses by default.
		self::occ('config:system:set', 'allow_local_remote_servers', '--value=true', '--type=boolean');
		foreach (self::CLASSES as $class) {
			$registered = self::ocs(self::$admin, 'POST', self::WEBHOOKS, ['httpMethod' => 'POST', 'uri' => self::SINK, 'event' => self::EVENTS . $class]);
			self::assertSame(200, $registered['status'], "$class: " . json_encode($registered['data']));
			self::$webhooks[] = $registered['data']['id'];
		}
	}

	public static function tearDownAfterClass(): void {
		foreach (self::$webhooks as $id) {
			self::ocs(self::$admin, 'DELETE', self::WEBHOOKS . "/$id");
		}
		self::$webhooks = [];
		self::occ('config:system:delete', 'allow_local_remote_servers');
		parent::tearDownAfterClass();
	}

	public function testAnAskApprovedAndRegisteredReachesTheSinkAsEachStepAndItsUseMovement(): void {
		[$person, $rut] = self::staffWithRut();
		$from = self::march(1, 0);
		$to = self::march(1, 4);

		$id = self::approvedAndRegistered(self::$officer, self::$director, $person, 'annualLeave', $from, $to);

		$use = self::movements($person, 'kind', 'use')[0];
		$request = static fn (string $state): array => ['request' => self::payload($id, $rut, 'annualLeave', 'Feriado legal', $from, $to, 5, $state)];
		self::assertSame(self::sorted([
			['RequestSubmitted', $request('pending')],
			['RequestDecided', $request('approved')],
			['MovementWritten', self::movement($use['id'], $rut, self::$year, $from, 'use', -5, $id)],
			['RequestRegistered', $request('registered')],
		]), self::sorted(self::about($id)));
	}

	public function testASickLeaveReachesTheSinkAsAusenteWithItsDatesAlone(): void {
		[, $rut] = self::staffWithRut();
		$from = self::march(2, 0);
		$to = self::march(2, 3);

		$recorded = self::recordsSickLeave(self::$officer, ['rut' => $rut, 'from' => $from, 'to' => $to]);

		self::assertSame(201, $recorded['status'], json_encode($recorded['data']));
		$id = $recorded['data']['request']['id'];
		self::assertSame([['RequestRegistered', ['request' => ['id' => $id, 'rut' => $rut, 'kind' => 'leave', 'leaveType' => 'absent', 'leaveTypeTitle' => 'Ausente',
			'from' => $from, 'to' => $to, 'measure' => null, 'days' => null, 'adjustedDays' => null, 'state' => 'registered', 'cancellation' => null]]]], self::about($id));
		self::assertStringNotContainsString('sickLeave', json_encode(self::about($id), JSON_THROW_ON_ERROR), 'no field names its type');
	}

	public function testAWithdrawnAndARejectedRequestReachTheSink(): void {
		[$person, $rut] = self::staffWithRut();
		$day = self::march(1, 1);
		$withdrawn = self::asks($person, 'administrativeDay', $day, $day)['data']['request']['id'];
		$rejected = self::asks($person, 'administrativeDay', self::march(1, 2), self::march(1, 2))['data']['request']['id'];

		self::assertSame(201, self::ocs($person, 'POST', self::APP . "/requests/$withdrawn/withdrawal")['status']);
		self::assertSame(201, self::ocs(self::$director, 'POST', self::APP . "/requests/$rejected/rejection", ['reason' => 'Turno de urgencia'])['status']);

		self::assertSame(self::sorted([
			['RequestSubmitted', ['request' => self::payload($withdrawn, $rut, 'administrativeDay', 'Días administrativos', $day, $day, 1, 'pending')]],
			['RequestWithdrawn', ['request' => self::payload($withdrawn, $rut, 'administrativeDay', 'Días administrativos', $day, $day, 1, 'withdrawn')]],
		]), self::sorted(self::about($withdrawn)));
		self::assertSame(self::sorted([['RequestSubmitted', 'pending'], ['RequestDecided', 'rejected']]),
			self::sorted(array_map(static fn (array $event): array => [$event[0], $event[1]['request']['state']], self::about($rejected))));
	}

	public function testAnAbsenceNoticeReachesTheSinkInformedAndAcknowledged(): void {
		$jefatura = self::person();
		$person = self::person();
		$rut = self::completes(self::$officer, $person, ['jefatura' => $jefatura, 'regime' => 'honorarios']);
		$from = self::march(2, 1);
		$id = self::asks($person, 'absenceNotice', $from, $from)['data']['request']['id'];

		self::assertSame(201, self::ocs($jefatura, 'POST', self::APP . "/requests/$id/acknowledgement")['status']);

		self::assertSame(self::sorted([['RequestSubmitted', 'informed'], ['RequestAcknowledged', 'acknowledged']]),
			self::sorted(array_map(static fn (array $event): array => [$event[0], $event[1]['request']['state']], self::about($id))));
		self::assertSame([$rut], array_unique(array_map(static fn (array $event): string => $event[1]['request']['rut'], self::about($id))));
	}

	public function testACancellationReachesTheSinkAskedNotConfirmedConfirmedAndRegistered(): void {
		[$person, $rut] = self::staffWithRut();
		$next = self::$year + 1;
		self::occ('recursos_humanos:grants', "--date=$next-01-01");
		$from = self::march(1, 0, $next);
		$to = self::march(1, 4, $next);
		$id = self::approvedAndRegistered(self::$officer, self::$director, $person, 'annualLeave', $from, $to);
		$cancellation = self::APP . "/requests/$id/cancellation";

		self::assertSame(201, self::ocs($person, 'POST', $cancellation)['status']);
		self::assertSame(201, self::ocs(self::$director, 'POST', "$cancellation/non-confirmation", ['reason' => 'Sin reemplazo'])['status']);
		self::assertSame(201, self::ocs($person, 'POST', $cancellation)['status']);
		self::assertSame(201, self::ocs(self::$director, 'POST', "$cancellation/confirmation")['status']);
		self::assertSame(201, self::ocs(self::$officer, 'POST', "$cancellation/registration")['status']);

		$returned = self::movements($person, 'kind', 'cancellation')[0];
		$request = static fn (string $state, string $cancellation): array => ['request' => self::payload($id, $rut, 'annualLeave', 'Feriado legal', $from, $to, 5, $state, $cancellation)];
		self::assertSame(self::sorted([
			['RequestCancellationAsked', $request('registered', 'asked')],
			['RequestCancellationNotConfirmed', $request('registered', 'notConfirmed')],
			['RequestCancellationAsked', $request('registered', 'asked')],
			['RequestCancellationConfirmed', $request('registered', 'confirmed')],
			['MovementWritten', self::movement($returned['id'], $rut, $next, $from, 'cancellation', 5, $id)],
			['RequestCancellationRegistered', $request('cancelled', 'confirmed')],
		]), self::sorted(self::only(self::about($id), 'Cancellation', 'cancellation')));
	}

	public function testANewHolidayReachesTheSinkAsTheRecountOfTheRequestButNotOfTheSickLeave(): void {
		$from = self::weekdayOf('november', 2, 0);
		$to = self::weekdayOf('november', 2, 4);
		[$person, $rut] = self::staffWithRut();
		$id = self::approvedAndRegistered(self::$officer, self::$director, $person, 'annualLeave', $from, $to);
		$sick = self::recordsSickLeave(self::$officer, ['rut' => $rut, 'from' => $from, 'to' => $to])['data']['request']['id'];
		$day = self::freeDay(self::$officer, $from, $to);
		$days = self::ocs($person, 'GET', self::APP . "/requests/$id")['data']['request']['days'];

		$added = self::ocs(self::$officer, 'POST', self::APP . '/holidays', ['date' => $day, 'name' => 'Aniversario comunal', 'scope' => 'local']);

		self::assertSame(201, $added['status'], json_encode($added['data']));
		$returned = self::movements($person, 'kind', 'holidayReturn')[0];
		self::assertSame(self::sorted([
			['RequestRecounted', ['request' => self::payload($id, $rut, 'annualLeave', 'Feriado legal', $from, $to, $days - 1, 'registered')]],
			['MovementWritten', self::movement($returned['id'], $rut, self::$year, $from, 'holidayReturn', 1, $id)],
		]), self::sorted(self::only(self::about($id), 'Recounted', 'holidayReturn')));
		self::assertSame(['RequestRegistered'], array_column(self::about($sick), 0), 'the Recount skips a Sick leave');

		self::assertSame(200, self::ocs(self::$officer, 'POST', self::APP . '/holidays/' . $added['data']['holiday']['id'] . '/removal')['status']);
	}

	/** @return array{string, string} a fresh person whose record HR completes without a Jefatura, so the Director decides, and their RUT */
	private static function staffWithRut(): array {
		$person = self::person();
		return [$person, self::completes(self::$officer, $person)];
	}

	/** @return array<string, mixed> a Request in days as its events carry it to an outside system */
	private static function payload(int $id, string $rut, string $leaveType, string $title, string $from, string $to, int|float $days, string $state, ?string $cancellation = null): array {
		return ['id' => $id, 'rut' => $rut, 'kind' => 'leave', 'leaveType' => $leaveType, 'leaveTypeTitle' => $title, 'from' => $from, 'to' => $to,
			'measure' => 'days', 'days' => $days, 'adjustedDays' => null, 'state' => $state, 'cancellation' => $cancellation];
	}

	/** @return array{movement: array<string, mixed>} an Annual leave Movement of a Request's as MovementWritten carries it to an outside system */
	private static function movement(int $id, string $rut, int $period, string $date, string $kind, int|float $quantity, int $request): array {
		return ['movement' => ['id' => $id, 'rut' => $rut, 'leaveType' => 'annualLeave', 'leaveTypeTitle' => 'Feriado legal', 'period' => $period, 'date' => $date,
			'kind' => $kind, 'quantity' => $quantity, 'request' => $request]];
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $events
	 * @return list<array{string, array<string, mixed>}> those whose class names $change, and the Movements of $kind
	 */
	private static function only(array $events, string $change, string $kind): array {
		return array_values(array_filter($events, static fn (array $event): bool => str_contains($event[0], $change) || ($event[1]['movement']['kind'] ?? null) === $kind));
	}

	/**
	 * The webhooks app's calls are sent, and what the sink received about Request $id: its own
	 * events and its Movements', each as its class's short name and its data.
	 *
	 * @return list<array{string, array<string, mixed>}>
	 */
	private static function about(int $id): array {
		self::occ('background-job:worker', '--interval=0', self::WEBHOOK_CALL);
		$received = json_decode((string)file_get_contents(self::SINK), true, flags: JSON_THROW_ON_ERROR);
		$events = array_map(static fn (array $body): array => [substr($body['event']['class'], strlen(self::EVENTS)), array_diff_key($body['event'], ['class' => 0])], $received);
		return array_values(array_filter($events, static fn (array $event): bool => ($event[1]['request']['id'] ?? $event[1]['movement']['request'] ?? null) === $id));
	}

	/**
	 * The webhooks app sends its queued calls in no set order within a second.
	 *
	 * @param list<array<mixed>> $events
	 * @return list<array<mixed>> the same events in one order
	 */
	private static function sorted(array $events): array {
		usort($events, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
		return $events;
	}
}
