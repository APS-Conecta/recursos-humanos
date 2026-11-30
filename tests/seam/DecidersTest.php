<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Deciders (recursos-humanos#13): an HR officer names a Stand-in for a Jefatura and a date range,
 * and while it runs the Jefatura's people's Requests reach the Stand-in, who decides «como
 * subrogante de» the Jefatura; an absent Jefatura (a registered absence covers today, or the
 * account is disabled) passes to the Director, and an absent Director to the Subdirector «(S)».
 * The Director's own Requests are decided outside the app, and HR registers them with the outside
 * document's number and date. Reassigning a Jefatura moves the pending Requests. A test that puts
 * an account in the Director's or the Subdirector's cargo group takes it out when it ends, so each
 * test reads only its own Director.
 */
class DecidersTest extends SeamTestCase {
	private const API = '/apps/recursos_humanos/api/v1';
	private const DIRECTOR = 'role-director-cesfam';
	private const SUBDIRECTOR = 'role-subdirector-jefe-tecnico';

	private static string $officer;
	private static int $year;
	/** @var list<array{string, string}> each account this test put in a cargo group, and the group */
	private array $cargos = [];

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		self::$year = self::thisYear();
		$recorded = self::ocs(self::$officer, 'POST', self::API . '/settings/delegation', ['number' => '77', 'date' => self::$year . '-01-01']);
		self::assertSame(201, $recorded['status'], json_encode($recorded['data']));
	}

	protected function tearDown(): void {
		foreach ($this->cargos as [$uid, $group]) {
			self::occ('group:removeuser', $group, $uid);
		}
		$this->cargos = [];
	}

	public function testAnActiveStandInDecidesTheJefaturasPeoplesRequestsAsSubroganteAndHearsOfTheNaming(): void {
		$jefatura = self::person();
		$rut = self::completes(self::$officer, $jefatura);
		$standIn = self::person();
		self::completes(self::$officer, $standIn, ['jefatura' => $jefatura]);
		$person = self::person();
		self::completes(self::$officer, $person, ['jefatura' => $jefatura]);
		$today = self::today();
		$last = self::$year . '-12-31';

		$named = self::names($rut, ['standIn' => $standIn, 'from' => $today, 'to' => $last]);

		self::assertSame(201, $named['status'], json_encode($named['data']));
		$standIns = $named['data']['person']['standIns'];
		self::assertSame([[$standIn, $today, $last, self::$officer]],
			array_map(static fn (array $named): array => [$named['standIn']['uid'], $named['from'], $named['to'], $named['setBy']['uid']], $standIns));
		self::assertSame($standIns, self::ocs($jefatura, 'GET', self::API . '/me')['data']['person']['standIns'], 'the Jefatura reads who stands in for them');
		$notice = self::notifications($standIn, $standIns[0]['id'], 'standIn')[0] ?? null;
		self::assertSame("Te nombraron subrogante de $jefatura", $notice['subject'] ?? null);
		self::assertStringContainsString("31 de diciembre de " . self::$year, $notice['message']);
		self::assertTrue(self::ocs($standIn, 'GET', self::API . '/me')['data']['roles']['standIn'], 'the menu shows «Por decidir»');

		self::assertSame(['standIn', [$standIn], $jefatura], self::decider($person));
		$id = self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 0))['data']['request']['id'];
		self::assertContains($id, self::toDecide($standIn));
		self::assertNotContains($id, self::toDecide($jefatura));
		self::assertSame(403, self::ocs($jefatura, 'POST', self::API . "/requests/$id/approval")['status'], 'the Stand-in decides while it runs');

		$approved = self::ocs($standIn, 'POST', self::API . "/requests/$id/approval");

		self::assertSame(201, $approved['status'], json_encode($approved['data']));
		$request = $approved['data']['request'];
		self::assertSame(['kind' => 'approved', 'actor' => $standIn, 'capacity' => 'standIn', 'delegation' => ['number' => '77', 'date' => self::$year . '-01-01'], 'note' => null],
			self::trail($request)[1]);
		self::assertSame($jefatura, $request['trail'][1]['standsInFor']['uid'] ?? null);
		self::assertContains('standInChain', array_column($request['ruleVersions'], 'rule'), 'a decision the Stand-in chain moved cites the establishment rule');
		self::assertStringContainsString("como subrogante de $jefatura", self::notification($person, $id)['message']);
		self::assertSame(['delegation', [$jefatura], null], self::decider($standIn), 'the Stand-in\'s own Requests stay with the Jefatura');
	}

	public function testAnAbsentJefaturaSendsRequestsToTheDirectorAndAnAbsentDirectorToTheSubdirectorMarkedS(): void {
		$director = $this->inCargo(self::DIRECTOR);
		$directorRut = self::completes(self::$officer, $director);
		$subdirector = $this->inCargo(self::SUBDIRECTOR);
		self::completes(self::$officer, $subdirector);
		$jefatura = self::person();
		$jefaturaRut = self::completes(self::$officer, $jefatura);
		$person = self::person();
		self::completes(self::$officer, $person, ['jefatura' => $jefatura]);
		self::assertSame(['delegation', [$jefatura], null], self::decider($person));

		// A Sick leave is a registered absence: it covers today, so the Jefatura is away.
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['rut' => $jefaturaRut, 'from' => self::today(), 'to' => self::today()])['status']);

		self::assertSame(['director', [$director], null], self::decider($person));
		$id = self::asks($person, 'administrativeDay', self::march(1, 0), self::march(1, 0))['data']['request']['id'];
		self::assertSame(403, self::ocs($jefatura, 'POST', self::API . "/requests/$id/approval")['status']);
		$approved = self::ocs($director, 'POST', self::API . "/requests/$id/approval")['data']['request'];
		self::assertSame(['kind' => 'approved', 'actor' => $director, 'capacity' => 'director', 'delegation' => null, 'note' => null], self::trail($approved)[1]);
		self::assertContains('standInChain', array_column($approved['ruleVersions'], 'rule'));

		self::assertSame(201, self::recordsSickLeave(self::$officer, ['rut' => $directorRut, 'from' => self::today(), 'to' => self::today()])['status']);

		self::assertSame(['subdirector', [$subdirector], null], self::decider($person));
		$second = self::asks($person, 'administrativeDay', self::march(1, 1), self::march(1, 1))['data']['request']['id'];
		self::assertContains($second, self::toDecide($subdirector));
		self::assertSame(404, self::ocs($director, 'POST', self::API . "/requests/$second/approval")['status'], 'the absent Director neither decides nor reads it');
		$decided = self::ocs($subdirector, 'POST', self::API . "/requests/$second/approval")['data']['request'];
		self::assertSame(['kind' => 'approved', 'actor' => $subdirector, 'capacity' => 'subdirector', 'delegation' => null, 'note' => null], self::trail($decided)[1]);
		self::assertStringContainsString('como Director/a (S)', self::notification($person, $second)['message']);
		self::assertSame(['director', [$director], null], self::decider($subdirector), 'the Subdirector\'s own Requests stay with the Director');
	}

	public function testADisabledJefaturaIsAbsentAndTheirPeoplesRequestsGoToTheDirector(): void {
		$director = $this->inCargo(self::DIRECTOR);
		$jefatura = self::person();
		$person = self::person();
		self::completes(self::$officer, $person, ['jefatura' => $jefatura]);

		self::occ('user:disable', $jefatura);

		self::assertSame(['director', [$director], null], self::decider($person));
	}

	public function testHrRegistersTheDirectorsOwnRequestOnlyWithTheOutsideDocumentsNumberAndDate(): void {
		$director = $this->inCargo(self::DIRECTOR);
		self::completes(self::$officer, $director);
		self::assertSame(['external', [], null], self::decider($director));
		$asked = self::asks($director, 'administrativeDay', self::march(1, 2), self::march(1, 2));
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$id = $asked['data']['request']['id'];
		self::assertSame('pending', $asked['data']['request']['state']);

		$notice = self::notification(self::$officer, $id);
		self::assertSame("$director pide días administrativos", $notice['subject'] ?? null);
		self::assertStringContainsString('«Por registrar»', $notice['message']);
		self::assertContains($id, array_column(self::ocs(self::$officer, 'GET', self::API . '/registrations')['data']['requests'], 'id'));
		$registers = static fn (string $viewer, array $document, int $request = 0): array => self::answer(self::ocs($viewer, 'POST', self::API . '/requests/' . ($request ?: $id) . '/outside-registration', $document));
		$tomorrow = (new DateTimeImmutable(self::today(), new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
		self::assertSame([403, ['message' => 'Solo Recursos Humanos registra las solicitudes.']], $registers($director, ['documentNumber' => '456', 'documentDate' => self::today()]));
		self::assertSame([422, ['message' => 'La solicitud del Director/a se decide fuera de la app: regístrala con el número y la fecha del documento externo.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")));
		self::assertSame(404, $registers(self::$officer, ['documentNumber' => '456', 'documentDate' => self::today()], 999_999_999)[0]);
		foreach ([
			[['documentNumber' => '  ', 'documentDate' => self::today()], 'Escribe el número del documento externo.'],
			[['documentNumber' => str_repeat('9', 65), 'documentDate' => self::today()], 'El número del documento externo va en a lo más 64 caracteres.'],
			[['documentNumber' => '456', 'documentDate' => ''], 'Elige la fecha del documento externo.'],
			[['documentNumber' => '456', 'documentDate' => 'ayer'], 'Elige la fecha del documento externo.'],
			[['documentNumber' => '456', 'documentDate' => $tomorrow], 'La fecha del documento externo no puede ser posterior a hoy.'],
		] as [$document, $refusal]) {
			self::assertSame([422, ['message' => $refusal]], $registers(self::$officer, $document), json_encode($document));
		}

		[$status, $registered] = $registers(self::$officer, ['documentNumber' => ' Decreto 456 ', 'documentDate' => self::today()]);

		self::assertSame(201, $status, json_encode($registered));
		$request = $registered['request'];
		self::assertSame(['registered', ['number' => 'Decreto 456', 'date' => self::today()]], [$request['state'], $request['outsideDocument']]);
		self::assertNotNull($request['folio']);
		self::assertSame([
			['kind' => 'asked', 'actor' => $director, 'capacity' => null, 'delegation' => null, 'note' => null],
			['kind' => 'registered', 'actor' => self::$officer, 'capacity' => null, 'delegation' => null, 'note' => null],
		], self::trail($request));
		self::assertSame(5, self::balance($director, 'administrativeDay')['balance'], 'six Administrative days a year, one registered');
		self::assertSame([422, ['message' => 'Esta solicitud ya está registrada.']], $registers(self::$officer, ['documentNumber' => '456', 'documentDate' => self::today()]));

		$person = self::person();
		self::completes(self::$officer, $person);
		$other = self::asks($person, 'administrativeDay', self::march(1, 2), self::march(1, 2))['data']['request']['id'];
		self::assertSame(201, self::ocs($director, 'POST', self::API . "/requests/$other/approval")['status']);
		self::assertSame([422, ['message' => 'Solo la solicitud del Director/a por registrar lleva documento externo.']],
			$registers(self::$officer, ['documentNumber' => '456', 'documentDate' => self::today()], $other));
		self::assertNull(self::ocs(self::$officer, 'POST', self::API . "/requests/$other/registration")['data']['request']['outsideDocument']);
	}

	public function testReassigningAJefaturaMovesPendingRequestsToTheNewDecider(): void {
		$old = self::person();
		$new = self::person();
		$person = self::person();
		$rut = self::completes(self::$officer, $person, ['jefatura' => $old]);
		$id = self::asks($person, 'administrativeDay', self::march(2, 0), self::march(2, 0))['data']['request']['id'];
		self::assertContains($id, self::toDecide($old));
		$assigns = static fn (string $viewer, string $rut, string $jefatura): array => self::answer(self::ocs($viewer, 'POST', self::API . "/people/$rut/jefatura", ['jefatura' => $jefatura]));
		self::assertSame([403, ['message' => 'Solo Recursos Humanos completa y cambia las fichas del personal.']], $assigns($old, $rut, $new));
		self::assertSame(404, $assigns(self::$officer, self::rut(), $new)[0]);
		self::assertSame([422, ['message' => 'Una persona no puede ser su propia jefatura.']], $assigns(self::$officer, $rut, $person));
		self::assertSame([422, ['message' => 'Esa jefatura no es una cuenta del establecimiento.']], $assigns(self::$officer, $rut, 'nobody-' . bin2hex(random_bytes(4))));

		[$status, $assigned] = $assigns(self::$officer, $rut, $new);

		self::assertSame(201, $status, json_encode($assigned));
		self::assertSame($new, $assigned['person']['jefatura']['uid']);
		$step = $assigned['person']['trail'][0];
		self::assertSame(['jefatura', self::$officer, $new], [$step['kind'], $step['actor']['uid'], $step['jefatura']['uid'] ?? null]);
		self::assertContains($id, self::toDecide($new));
		self::assertNotContains($id, self::toDecide($old));
		self::assertSame(404, self::ocs($old, 'POST', self::API . "/requests/$id/approval")['status'], 'the former Jefatura no longer reads it');
		self::assertSame('delegation', self::ocs($new, 'POST', self::API . "/requests/$id/approval")['data']['request']['trail'][1]['capacity']);
	}

	public function testOnlyHrNamesAStandInForAJefaturaOfSomeoneForARealRange(): void {
		$jefatura = self::person();
		$rut = self::completes(self::$officer, $jefatura);
		$person = self::person();
		$personRut = self::completes(self::$officer, $person, ['jefatura' => $jefatura]);
		$standIn = self::person();
		$director = $this->inCargo(self::DIRECTOR);
		$directorRut = self::completes(self::$officer, $director);
		self::completes(self::$officer, self::person(), ['jefatura' => $director]);
		$today = self::today();
		$range = ['standIn' => $standIn, 'from' => $today, 'to' => self::$year . '-12-31'];

		self::assertSame([403, ['message' => 'Solo Recursos Humanos completa y cambia las fichas del personal.']], self::answer(self::names($rut, $range, $jefatura)));
		self::assertSame(404, self::names(self::rut(), $range)['status']);
		foreach ([
			[$rut, ['standIn' => ''], 'Elige quién subroga a la jefatura.'],
			[$rut, ['standIn' => 'nobody-' . bin2hex(random_bytes(4))], 'Esa persona no es una cuenta del establecimiento.'],
			[$rut, ['standIn' => $jefatura], 'Una jefatura no puede subrogarse a sí misma.'],
			[$rut, ['from' => 'mañana'], 'Elige la fecha de inicio.'],
			[$rut, ['to' => '31-12'], 'Elige la fecha de término.'],
			[$rut, ['from' => self::$year . '-12-31', 'to' => self::$year . '-01-01'], 'La fecha de término es anterior a la de inicio.'],
			[$personRut, [], 'Esta persona no es jefatura de nadie: asígnala como jefatura antes de nombrar quien la subrogue.'],
			[$directorRut, [], 'Al Director/a no se le nombra subrogante: lo subroga el Subdirector/a.'],
		] as [$of, $change, $refusal]) {
			self::assertSame([422, ['message' => $refusal]], self::answer(self::names($of, array_replace($range, $change))), $refusal);
		}

		$next = self::$year + 1;
		self::assertSame(201, self::names($rut, ['standIn' => $standIn, 'from' => "$next-01-01", 'to' => "$next-01-31"])['status']);
		self::assertSame(['delegation', [$jefatura], null], self::decider($person), 'a Stand-in named for later does not decide today');
	}

	/** An account in a cargo group, taken out of it when the test ends. */
	private function inCargo(string $group): string {
		$uid = self::person();
		self::joins($uid, $group);
		$this->cargos[] = [$uid, $group];
		return $uid;
	}

	/**
	 * «Nombrar subrogante» for the Jefatura of $rut, as the HR officer unless $viewer says otherwise.
	 *
	 * @param array<string, mixed> $named
	 * @return array{status: int, data: mixed}
	 */
	private static function names(string $rut, array $named, ?string $viewer = null): array {
		return self::ocs($viewer ?? self::$officer, 'POST', self::API . "/people/$rut/stand-ins", $named);
	}

	/** @return array{string, list<string>, ?string} who decides the person's Requests, as «Mis días» reads it: the capacity, the accounts and whom they stand in for */
	private static function decider(string $person): array {
		$decider = self::ocs($person, 'GET', self::API . '/me')['data']['person']['decider'];
		return [$decider['capacity'], array_column($decider['accounts'], 'uid'), $decider['standsInFor']['uid'] ?? null];
	}

	/** @return list<int> the ids in the viewer's «Por decidir» */
	private static function toDecide(string $viewer): array {
		return array_column(self::ocs($viewer, 'GET', self::API . '/decisions')['data']['requests'], 'id');
	}
}
