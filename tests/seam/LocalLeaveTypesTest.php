<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;


/**
 * Local leave types (recursos-humanos#11): an HR officer adds the establishment's own permisos,
 * counted in days or hours, in días hábiles or corridos; each grants its days or hours per year
 * to the staff under the Estatuto APS by Movement, appears in «Mis días» and in «Nueva
 * solicitud», and goes straight to «Por registrar» when it needs no approval. Changing its days
 * per year adds a dated version, which Normativa lists; what was already granted and counted
 * keeps its version. A type that allows half days takes them, and one that does not refuses them
 * (recursos-humanos#9). The days asked are in the first two weeks of March, which hold no Public
 * holiday in any year, so the suite reads the same any day it runs.
 */
class LocalLeaveTypesTest extends SeamTestCase {
	private const API = '/apps/recursos_humanos/api/v1';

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

	public function testANewLocalTypeGrantsTheYearToEstatutoApsStaffAndIsAskedLikeALegalOne(): void {
		$staff = self::staff();
		$honorarios = self::person();
		self::completes(self::$officer, $honorarios, ['regime' => 'honorarios']);
		$name = self::unique('Día de cumpleaños');

		$added = self::adds(['name' => $name, 'perYear' => 3, 'halfDays' => true, 'lapses' => true]);

		self::assertSame(201, $added['status'], json_encode($added['data']));
		$type = $added['data']['localLeaveType'];
		$id = $type['id'];
		self::assertMatchesRegularExpression('/^local-\d+$/', $id);
		self::assertSame(['name' => $name, 'measure' => 'days', 'unit' => 'habiles', 'perYear' => 3, 'halfDays' => true, 'lapses' => true, 'needsApproval' => true],
			array_intersect_key($type, array_flip(['name', 'measure', 'unit', 'perYear', 'halfDays', 'lapses', 'needsApproval'])));
		self::assertContains($type, self::ocs($staff, 'GET', self::API . '/local-leave-types')['data']['localLeaveTypes']);

		self::assertSame(['leaveType' => $id, 'leaveTypeTitle' => $name, 'measure' => 'days', 'period' => self::$year, 'unit' => 'habiles', 'halves' => true, 'balance' => 3, 'granted' => 3, 'available' => 3],
			self::balance($staff, $id), '«Mis días» shows the year granted at once');
		$grant = self::movements($staff, 'leaveType', $id)[0];
		self::assertSame(['leaveTypeTitle' => $name, 'kind' => 'grant', 'quantity' => 3], array_intersect_key($grant, ['leaveTypeTitle' => 0, 'kind' => 0, 'quantity' => 0]));
		self::assertSame(['rule' => $id, 'version' => 1, 'title' => $name], $grant['ruleVersion']);
		self::assertSame(0, self::balance($honorarios, $id)['balance'], 'on honorarios, nothing');
		self::assertSame([], self::movements($honorarios, 'leaveType', $id));

		$listed = array_column(self::ocs($staff, 'GET', self::API . '/leave-types')['data']['leaveTypes'], null, 'id')[$id];
		self::assertSame(['id' => $id, 'title' => $name, 'balance' => true, 'unit' => 'habiles', 'days' => null, 'relationships' => [], 'measure' => 'days', 'needsApproval' => true], $listed);

		$asked = self::ocs($staff, 'POST', self::API . '/requests', ['leaveType' => $id, 'from' => self::march(1, 0), 'to' => self::march(1, 1)]);
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$request = $asked['data']['request'];
		self::assertSame(['pending', 2, $name, 'days'], [$request['state'], $request['days'], $request['leaveTypeTitle'], $request['measure']]);
		self::assertSame([['rule' => $id, 'version' => 1]], array_map(static fn (array $rule): array => ['rule' => $rule['rule'], 'version' => $rule['version']], $request['ruleVersions']));
		self::assertSame([422, ['message' => sprintf('%d: pides 2 días hábiles y tu disponible es 1: saldo 3 menos 2 en solicitudes en curso.', self::$year)]],
			self::answer(self::ocs($staff, 'POST', self::API . '/requests', ['leaveType' => $id, 'from' => self::march(2, 0), 'to' => self::march(2, 1)])));
		self::assertSame(201, self::ocs(self::$director, 'POST', self::API . "/requests/{$request['id']}/approval")['status']);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/{$request['id']}/registration")['status']);
		self::assertSame(1, self::balance($staff, $id)['balance'], '3 granted, 2 used');
	}

	public function testChangingTheDaysPerYearAddsADatedVersionThatNormativaListsAndPastCountsKeepTheirs(): void {
		$staff = self::staff();
		$name = self::unique('Permiso por mudanza');
		$id = self::adds(['name' => $name, 'unit' => 'corridos', 'perYear' => 2])['data']['localLeaveType']['id'];
		$next = self::$year + 1;
		$today = self::today();

		$changed = self::ocs(self::$officer, 'POST', self::API . "/local-leave-types/$id/versions", ['perYear' => 4, 'from' => "$next-01-01"]);

		self::assertSame(201, $changed['status'], json_encode($changed['data']));
		self::assertSame(2, $changed['data']['localLeaveType']['perYear'], 'still 2 today');
		self::assertSame([['version' => 1, 'perYear' => 2, 'from' => $today], ['version' => 2, 'perYear' => 4, 'from' => "$next-01-01"]],
			$changed['data']['localLeaveType']['versions']);
		$normativa = array_values(array_filter(self::ocs($staff, 'GET', self::API . '/rules')['data']['rules'], static fn (array $rule): bool => $rule['rule'] === $id));
		self::assertSame([[1, $today, $name, true], [2, "$next-01-01", $name, true]],
			array_map(static fn (array $rule): array => [$rule['version'], $rule['from'], $rule['title'], $rule['establishmentRule']], $normativa));
		self::assertSame(['2 días corridos por año.', '4 días corridos por año.'], array_column($normativa, 'summary'));

		self::occ('recursos_humanos:grants', "--date=$next-01-01");
		$grants = array_map(static fn (array $grant): array => [$grant['period'], $grant['quantity'], $grant['ruleVersion']['version']], self::movements($staff, 'leaveType', $id));
		self::assertSame([[$next, 4, 2], [self::$year, 2, 1]], $grants, 'this year keeps version 1; next year is granted by version 2');
		self::assertSame(2, self::balance($staff, $id)['balance']);
		$asked = self::ocs($staff, 'POST', self::API . '/requests', ['leaveType' => $id, 'from' => self::march(1, 0), 'to' => self::march(1, 0)]);
		self::assertSame([['rule' => $id, 'version' => 1]], array_map(static fn (array $rule): array => ['rule' => $rule['rule'], 'version' => $rule['version']], $asked['data']['request']['ruleVersions']));

		$versions = self::API . "/local-leave-types/$id/versions";
		self::assertSame(403, self::ocs($staff, 'POST', $versions, ['perYear' => 5, 'from' => "$next-06-01"])['status']);
		self::assertSame([404, ['message' => 'No encontramos ese permiso local.']],
			self::answer(self::ocs(self::$officer, 'POST', self::API . '/local-leave-types/local-999999/versions', ['perYear' => 5, 'from' => "$next-06-01"])));
		self::assertSame([422, ['message' => 'Elige desde cuándo rige la nueva versión: hoy o un día posterior, porque lo ya concedido y contado no cambia.']],
			self::answer(self::ocs(self::$officer, 'POST', $versions, ['perYear' => 5, 'from' => (self::$year - 1) . '-12-31'])));
		self::assertSame([422, ['message' => 'Elige desde cuándo rige la nueva versión: hoy o un día posterior, porque lo ya concedido y contado no cambia.']],
			self::answer(self::ocs(self::$officer, 'POST', $versions, ['perYear' => 5, 'from' => 'mañana'])));
		self::assertSame([422, ['message' => sprintf('Ya hay una versión vigente desde el 1 de enero de %d: la nueva rige desde un día posterior.', $next)]],
			self::answer(self::ocs(self::$officer, 'POST', $versions, ['perYear' => 5, 'from' => "$next-01-01"])));
		self::assertSame([422, ['message' => 'Los días por año van de 0,5 a 366, en días enteros o medios días.']],
			self::answer(self::ocs(self::$officer, 'POST', $versions, ['perYear' => 0.25, 'from' => "$next-06-01"])));
		self::assertSame(2, count(array_filter(self::ocs($staff, 'GET', self::API . '/rules')['data']['rules'], static fn (array $rule): bool => $rule['rule'] === $id)), 'the refusals added no version');
	}

	public function testAnHourBasedTypeStoresItsQuantitiesInHours(): void {
		$staff = self::staff();
		$name = self::unique('Horas para trámites');
		$id = self::adds(['name' => $name, 'measure' => 'hours', 'perYear' => 16, 'needsApproval' => false])['data']['localLeaveType']['id'];
		$day = self::march(1, 1);

		self::assertSame(['measure' => 'hours', 'balance' => 16, 'granted' => 16], array_intersect_key(self::balance($staff, $id), ['measure' => 0, 'balance' => 0, 'granted' => 0]));
		$preview = self::previews($staff, ['leaveType' => $id, 'from' => $day, 'hours' => 2.5]);
		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([$day, 2.5, [['year' => self::$year, 'days' => 2.5]], [], 16], [$preview['data']['to'], $preview['data']['days'], $preview['data']['years'], $preview['data']['errors'],
			$preview['data']['available'][0]['available']]);

		$asked = self::ocs($staff, 'POST', self::API . '/requests', ['leaveType' => $id, 'from' => $day, 'hours' => 2.5]);

		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$request = $asked['data']['request'];
		self::assertSame([$day, $day, 2.5, 'hours'], [$request['from'], $request['to'], $request['days'], $request['measure']]);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/{$request['id']}/registration")['status']);
		self::assertSame(13.5, self::balance($staff, $id)['balance'], '16 hours granted, 2,5 used');
		self::assertSame(['grant' => 16, 'use' => -2.5], array_column(self::movements($staff, 'leaveType', $id), 'quantity', 'kind'));

		$sends = static fn (array $asked): array => self::answer(self::ocs($staff, 'POST', self::API . '/requests', ['leaveType' => $id, 'from' => self::march(2, 0)] + $asked));
		foreach ([[], ['hours' => 0], ['hours' => 24.5], ['hours' => 1.25]] as $hours) {
			self::assertSame([422, ['message' => 'Las horas van de 0,5 a 24, en horas enteras o medias horas.']], $sends($hours), json_encode($hours));
		}
		self::assertSame([422, ['message' => sprintf('%d: pides 14 horas y tu disponible es 13,5: saldo 13,5.', self::$year)]], $sends(['hours' => 14]));
		self::assertSame([422, ['message' => 'Un permiso en horas es de un solo día: «Hasta» es el mismo día que «Desde».']], $sends(['to' => self::march(2, 1), 'hours' => 1]));
		self::assertSame([422, ['message' => 'Solo un permiso en horas lleva horas.']],
			self::answer(self::ocs($staff, 'POST', self::API . '/requests', ['leaveType' => 'administrativeDay', 'from' => self::march(2, 0), 'to' => self::march(2, 0), 'hours' => 2])));
	}

	public function testATypeWithoutApprovalGoesStraightToPorRegistrar(): void {
		$staff = self::staff();
		$id = self::adds(['name' => self::unique('Permiso por donación de sangre'), 'perYear' => 1, 'needsApproval' => false])['data']['localLeaveType']['id'];

		$asked = self::ocs($staff, 'POST', self::API . '/requests', ['leaveType' => $id, 'from' => self::march(1, 2), 'to' => self::march(1, 2)]);

		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$request = $asked['data']['request'];
		self::assertSame(['approved', null, ['asked']], [$request['state'], $request['decider'], array_column($request['trail'], 'kind')]);
		self::assertNotContains($request['id'], array_column(self::ocs(self::$director, 'GET', self::API . '/decisions')['data']['requests'], 'id'), 'it skips «Por decidir»');
		self::assertContains($request['id'], array_column(self::ocs(self::$officer, 'GET', self::API . '/registrations')['data']['requests'], 'id'));
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/{$request['id']}/registration")['status']);
		self::assertSame(0, self::balance($staff, $id)['balance']);
	}

	public function testALocalTypeTakesHalfDaysOnlyWhenItAllowsThem(): void {
		$staff = self::staff();
		$halves = self::adds(['name' => self::unique('Trámite personal'), 'perYear' => 2, 'halfDays' => true])['data']['localLeaveType']['id'];
		$wholeName = self::unique('Día de la familia');
		$whole = self::adds(['name' => $wholeName, 'perYear' => 2, 'halfDays' => false])['data']['localLeaveType']['id'];
		$day = self::march(2, 3);
		$morning = static fn (string $type): array => ['leaveType' => $type, 'from' => $day, 'to' => $day, 'half' => 'morning'];

		$preview = self::previews($staff, $morning($halves));

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame([0.5, []], [$preview['data']['days'], $preview['data']['errors']]);
		$asked = self::sends($staff, $morning($halves));
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		$id = $asked['data']['request']['id'];
		self::assertSame(201, self::ocs(self::$director, 'POST', self::API . "/requests/$id/approval")['status']);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::API . "/requests/$id/registration")['status']);
		self::assertSame(1.5, self::balance($staff, $halves)['balance'], 'registration takes 0,5 off its Balance');
		$refused = [422, ['message' => "$wholeName: se pide por días enteros."]];
		self::assertSame($refused, self::answer(self::previews($staff, $morning($whole))));
		self::assertSame($refused, self::answer(self::sends($staff, $morning($whole))));
	}

	public function testAddingALocalTypeRefusesWhatItCannotHold(): void {
		$name = self::unique('Permiso de prueba');
		self::assertSame(403, self::ocs(self::person(), 'POST', self::API . '/local-leave-types', self::type(['name' => $name]))['status']);
		foreach ([
			'Escribe el nombre del permiso.' => ['name' => '  '],
			'El nombre va en a lo más 100 caracteres.' => ['name' => str_repeat('a', 101)],
			'Ya hay un tipo de permiso con ese nombre.' => ['name' => 'feriado LEGAL'],
			'Elige si se cuenta en días o en horas.' => ['name' => $name, 'measure' => 'weeks'],
			'Elige si se cuenta en días hábiles o en días corridos.' => ['name' => $name, 'unit' => 'semanas'],
			'Los días por año van de 0,5 a 366, en días enteros o medios días.' => ['name' => $name, 'perYear' => 367],
			'Las horas por año van de 0,5 a 8784, en horas enteras o medias horas.' => ['name' => $name, 'measure' => 'hours', 'perYear' => 8784.5],
			'Un permiso en horas no lleva medios días.' => ['name' => $name, 'measure' => 'hours', 'halfDays' => true],
		] as $message => $change) {
			self::assertSame([422, ['message' => $message]], self::answer(self::ocs(self::$officer, 'POST', self::API . '/local-leave-types', self::type($change))), $message);
		}
		foreach ([0, 0.25, -1] as $perYear) {
			self::assertSame([422, ['message' => 'Los días por año van de 0,5 a 366, en días enteros o medios días.']],
				self::answer(self::ocs(self::$officer, 'POST', self::API . '/local-leave-types', self::type(['name' => $name, 'perYear' => $perYear]))));
		}

		self::assertSame(201, self::adds(['name' => str_repeat('b', 95) . substr($name, -5)])['status'], '100 characters fit');
		self::assertSame(201, self::adds(['name' => $name])['status']);
		self::assertSame([422, ['message' => 'Ya hay un tipo de permiso con ese nombre.']],
			self::answer(self::adds(['name' => ' ' . mb_strtoupper($name) . ' '])));
	}

	/**
	 * An account under the Estatuto APS since 2019, without a Jefatura, so the Director decides its Requests.
	 */
	private static function staff(): string {
		$staff = self::person();
		self::completes(self::$officer, $staff);
		return $staff;
	}

	/** A name no other run has used. */
	private static function unique(string $name): string {
		return $name . ' ' . bin2hex(random_bytes(2));
	}

	/**
	 * HR adds a Local leave type: in days, días hábiles, with approval, but for these fields.
	 *
	 * @param array<string, mixed> $change
	 * @return array{status: int, data: mixed}
	 */
	private static function adds(array $change): array {
		return self::ocs(self::$officer, 'POST', self::API . '/local-leave-types', self::type($change));
	}

	/**
	 * @param array<string, mixed> $change
	 * @return array<string, mixed> a Local leave type's fields, with these changed
	 */
	private static function type(array $change): array {
		return array_replace(['name' => '', 'measure' => 'days', 'unit' => 'habiles', 'perYear' => 1, 'halfDays' => false, 'lapses' => false, 'needsApproval' => true], $change);
	}
}
