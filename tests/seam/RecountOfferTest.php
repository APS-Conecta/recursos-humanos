<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * The Recount offer of a late Rule version (recursos-humanos#47; ADR 0002). Each test acts out an
 * app update: the instance's seeds/rule-versions.json gains Rule versions, and `occ
 * maintenance:repair` loads them as an upgrade does. A loaded version stays in the instance, so
 * this class runs last (phpunit.seam.xml) and gives the seed back as the app ships it when it ends.
 *
 * Its days follow the day the app reads. Each version it ships takes effect this year, on or
 * before today, so it arrives late, except the last test's, which takes effect in the open year.
 * This year is a Closed year: YearCloseTest closed it, or the Year close here does when the class
 * runs alone, after the people's records got this year's grants. Next year is the open year, where
 * their grants and the Registered Request lie.
 */
class RecountOfferTest extends SeamTestCase {
	private const SEED = __DIR__ . '/../../seeds/rule-versions.json';
	private const HR = 'role-recursos-humanos';
	private const OFFERS = self::APP . '/recount-offers';
	private const REASON = 'Dictamen que aplica la ley desde su fecha.';

	/** The seed as the app ships it. */
	private static string $shipped;
	private static string $officer;
	private static string $director;
	/** A Registered Training Request, Monday to Saturday, in the first week of March of the open year. */
	private static string $registered;
	private static string $registeredName;
	/** The same Training Request, approved and not Registered. */
	private static string $approved;
	private static string $approvedName;
	/** A Training Request, Friday to Monday in March of the open year, Registered after the first late version loaded. */
	private static string $registeredLater;
	/** Under the Estatuto APS from 1 January this year, with one month of prior service: Annual leave from 2 December this year. */
	private static string $joiner;
	private static string $joinerName;
	private static int $closed;
	private static int $open;

	public static function setUpBeforeClass(): void {
		self::$shipped = (string)file_get_contents(self::SEED);
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
		self::$director = self::person();
		self::joins(self::$director, 'role-director-cesfam');
		self::$closed = self::thisYear();
		self::$open = self::thisYear() + 1;
		[self::$registered, self::$registeredName] = self::named('Rosario Quintanilla');
		[self::$approved, self::$approvedName] = self::named('Ignacio Barahona');
		self::$registeredLater = self::staff(self::$officer);
		$january = self::$closed . '-01-01';
		[self::$joiner, self::$joinerName] = self::named('Begoña Echeverría', ['startDate' => $january, 'priorMonths' => 1, 'regimeFrom' => $january]);
		self::occ('recursos_humanos:year-close', '--date=' . self::$open . '-01-01');
		self::occ('recursos_humanos:grants', '--date=' . self::$open . '-01-01');
		$from = self::march(1, 0, self::$open);
		$to = self::march(1, 5, self::$open);
		self::approvedAndRegistered(self::$officer, self::$director, self::$registered, 'training', $from, $to);
		self::approved(self::$director, self::$approved, 'training', $from, $to);
	}

	public static function tearDownAfterClass(): void {
		file_put_contents(self::SEED, self::$shipped);
		parent::tearDownAfterClass();
	}

	public function testALateRuleVersionOffersTheRecountFromItsDate(): void {
		$before = self::movementsOf(self::$registered);
		$end = self::auditLogEnd();

		self::updateShips(self::trainingInDiasCorridos());

		$offers = self::ocs(self::$officer, 'GET', self::OFFERS);
		self::assertSame(200, $offers['status'], json_encode($offers['data']));
		self::assertCount(1, $offers['data']['offers'], 'the install loaded late versions that changed no Balance, and opened no offer');
		$offer = $offers['data']['offers'][0];
		self::assertSame(['from' => self::today(), 'versions' => [['rule' => 'trainingDays', 'version' => 2, 'title' => 'Capacitación', 'from' => self::today()]],
			'state' => 'open', 'reason' => null, 'settledBy' => null, 'settledAt' => null], self::withoutLoadedAt($offer));
		// Monday to Saturday is 5 días hábiles and 6 días corridos: the Balance gives one day more.
		self::assertSame([self::line(self::$registered, self::$registeredName, 'training', 'Capacitación', -1)], self::recountOf($offer['id'], self::$registered),
			'the Registered Request from its date, in the open year');
		self::assertSame([], self::recountOf($offer['id'], self::$approved), 'a Request not yet Registered is counted when it is');
		self::assertSame($before, self::movementsOf(self::$registered), 'nothing is written until HR confirms');
		self::assertSame(['Llegó normativa con fecha pasada'], array_column(self::notifications(self::$officer, $offer['id'], 'recountOffer'), 'subject'));
		self::assertContains(['--', 'Recursos Humanos: Recount offer ' . $offer['id'] . ' opened'], self::audited($end));
		foreach ([self::$registered, self::$approved] as $staff) {
			self::assertSame([], self::notifications($staff, $offer['id'], 'recountOffer'));
			self::assertSame(403, self::ocs($staff, 'GET', self::OFFERS)['status'], 'only HR sees the offer');
			self::assertSame(403, self::ocs($staff, 'GET', self::OFFERS . '/' . $offer['id'] . '/recount')['status']);
		}

		// Friday to Monday: 4 días corridos as the version counts them, 2 días hábiles before it.
		self::approvedAndRegistered(self::$officer, self::$director, self::$registeredLater, 'training', self::march(1, 4, self::$open), self::march(2, 0, self::$open));
		self::assertSame([], self::recountOf($offer['id'], self::$registeredLater), 'a Request Registered after the version loaded is counted by it already');
	}

	public function testASecondLateVersionMergesIntoTheOpenOfferFromTheEarliestDate(): void {
		$first = self::ocs(self::$officer, 'GET', self::OFFERS)['data']['offers'][0];

		self::updateShips(self::trainingInDiasCorridos(), self::sevenAdministrativeDays());

		$offers = self::ocs(self::$officer, 'GET', self::OFFERS)['data']['offers'];
		self::assertCount(1, $offers, 'the open offer takes the second version');
		self::assertSame($first['id'], $offers[0]['id']);
		$january = self::thisYear() . '-01-01';
		self::assertSame(['from' => $january, 'versions' => [
			['rule' => 'trainingDays', 'version' => 2, 'title' => 'Capacitación', 'from' => self::today()],
			['rule' => 'administrativeDays', 'version' => 2, 'title' => 'Días administrativos', 'from' => $january],
		], 'state' => 'open', 'reason' => null, 'settledBy' => null, 'settledAt' => null], self::withoutLoadedAt($offers[0]));
		// One preview from 1 January: this year's grants are in the Closed year and stay as written.
		self::assertSame([
			self::line(self::$registered, self::$registeredName, 'administrativeDay', 'Días administrativos', 1),
			self::line(self::$registered, self::$registeredName, 'training', 'Capacitación', -1),
		], self::recountOf($first['id'], self::$registered));
		self::assertSame([self::line(self::$approved, self::$approvedName, 'administrativeDay', 'Días administrativos', 1)], self::recountOf($first['id'], self::$approved));
		self::assertSame([], array_filter(self::ocs(self::$officer, 'GET', self::OFFERS . '/' . $first['id'] . '/recount')['data']['recount'],
			static fn (array $line): bool => $line['year'] <= self::$closed), 'no year up to the Closed year is recounted');
		self::assertCount(1, self::notifications(self::$officer, $first['id'], 'recountOffer'), 'HR heard of the offer once');
	}

	public function testDismissingKeepsTheReasonAndWritesNothing(): void {
		$id = self::ocs(self::$officer, 'GET', self::OFFERS)['data']['offers'][0]['id'];
		$before = self::movementsOf(self::$registered);
		$end = self::auditLogEnd();

		foreach (['confirmation', 'dismissal'] as $settle) {
			self::assertSame(403, self::ocs(self::$registered, 'POST', self::OFFERS . "/$id/$settle", ['reason' => self::REASON])['status'], 'only HR settles it');
			self::assertSame([422, ['message' => 'Escribe el motivo: queda en el historial de «Normativa».']], self::answer(self::ocs(self::$officer, 'POST', self::OFFERS . "/$id/$settle", ['reason' => ' '])));
			self::assertSame([422, ['message' => 'El motivo va en a lo más 1000 caracteres.']], self::answer(self::ocs(self::$officer, 'POST', self::OFFERS . "/$id/$settle", ['reason' => str_repeat('a', 1001)])));
			self::assertSame([404, ['message' => 'No encontramos ese recálculo.']], self::answer(self::ocs(self::$officer, 'POST', self::OFFERS . '/' . ($id + 1000) . "/$settle", ['reason' => self::REASON])));
		}
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::OFFERS . '/' . ($id + 1000) . '/recount')['status']);

		$dismissed = self::ocs(self::$officer, 'POST', self::OFFERS . "/$id/dismissal", ['reason' => self::REASON]);

		self::assertSame(200, $dismissed['status'], json_encode($dismissed['data']));
		self::assertSame(['dismissed', self::REASON, ['uid' => self::$officer, 'name' => self::$officer]],
			[$dismissed['data']['offer']['state'], $dismissed['data']['offer']['reason'], $dismissed['data']['offer']['settledBy']]);
		self::assertSame($before, self::movementsOf(self::$registered), 'a dismissal writes nothing');
		self::assertSame([['dismissed', self::REASON]], self::history(), 'the history keeps it');
		self::assertSame([[self::$officer, "Recursos Humanos: Recount offer $id dismissed"]], self::audited($end));
		foreach (['confirmation', 'dismissal'] as $settle) {
			self::assertSame([422, ['message' => 'Este recálculo ya se resolvió.']], self::answer(self::ocs(self::$officer, 'POST', self::OFFERS . "/$id/$settle", ['reason' => self::REASON])));
		}
		self::assertSame([422, ['message' => 'Este recálculo ya se resolvió.']], self::answer(self::ocs(self::$officer, 'GET', self::OFFERS . "/$id/recount")));
	}

	public function testAVersionAfterADismissalOffersFromItsOwnDateAndConfirmingWritesEachDifference(): void {
		$notified = [self::appNotifications(self::$registered), self::appNotifications(self::$approved)];
		$end = self::auditLogEnd();

		self::updateShips(self::trainingInDiasCorridos(), self::sevenAdministrativeDays(), self::sixTrainingDays());

		$offer = self::ocs(self::$officer, 'GET', self::OFFERS)['data']['offers'][0];
		self::assertSame(['from' => self::today(), 'versions' => [['rule' => 'trainingDays', 'version' => 3, 'title' => 'Capacitación', 'from' => self::today()]],
			'state' => 'open', 'reason' => null, 'settledBy' => null, 'settledAt' => null], self::withoutLoadedAt($offer), 'a new offer, of the new version only');
		// Six days granted instead of five; the Request still counts 6 días corridos.
		self::assertSame([self::line(self::$registered, self::$registeredName, 'training', 'Capacitación', 1)], self::recountOf($offer['id'], self::$registered),
			'the dismissed versions are not offered again');
		self::assertCount(1, self::notifications(self::$officer, $offer['id'], 'recountOffer'));

		$confirmed = self::ocs(self::$officer, 'POST', self::OFFERS . '/' . $offer['id'] . '/confirmation', ['reason' => self::REASON]);

		self::assertSame(200, $confirmed['status'], json_encode($confirmed['data']));
		self::assertSame('confirmed', $confirmed['data']['offer']['state']);
		$corrections = array_map(static fn (array $movement): array => [$movement['period'], $movement['leaveType'], $movement['quantity'], $movement['actor']['uid'], $movement['reason']],
			self::movements(self::$registered, 'kind', 'correction'));
		self::assertSame([[self::$open, 'training', 1, self::$officer, 'Recálculo por normativa con fecha pasada: ' . self::REASON]], $corrections);
		self::assertSame([['confirmed', self::REASON], ['dismissed', self::REASON]], self::history());
		self::assertSame([self::appNotifications(self::$registered), self::appNotifications(self::$approved)], $notified, 'confirming notifies nobody');
		self::assertContains([self::$officer, 'Recursos Humanos: Recount offer ' . $offer['id'] . ' confirmed'], self::audited($end));
	}

	public function testALateVersionOfARuleNoMovementCitesOffersTheRecountItChanges(): void {
		$before = self::ocs(self::$officer, 'GET', self::OFFERS)['data']['offers'];

		self::updateShips(self::thirtySixMonthsBeforeAnnualLeave());

		$offers = self::ocs(self::$officer, 'GET', self::OFFERS)['data']['offers'];
		self::assertCount(count($before) + 1, $offers, 'a new offer');
		$january = self::$closed . '-01-01';
		self::assertSame(['from' => $january, 'versions' => [['rule' => 'annualLeaveEligibility', 'version' => 2, 'title' => 'Feriado legal: meses de servicio', 'from' => $january]],
			'state' => 'open', 'reason' => null, 'settledBy' => null, 'settledAt' => null], self::withoutLoadedAt($offers[0]));
		// 36 months of service, one of them prior, start Annual leave in December of the year after
		// the open year: the open year's grant of 15 days is no longer due.
		self::assertSame([self::line(self::$joiner, self::$joinerName, 'annualLeave', 'Feriado legal', -15)], self::recountOf($offers[0]['id'], self::$joiner));
		self::assertSame([], self::recountOf($offers[0]['id'], self::$registered), 'service since 2019 meets either requirement');
	}

	public function testAVersionDatedAfterTodayOpensNoOfferAndJoinsNone(): void {
		$before = self::ocs(self::$officer, 'GET', self::OFFERS)['data']['offers'];
		self::assertSame('open', $before[0]['state'], 'an open offer a late version would join');

		// 7 Training days from 1 January of the open year, the day its Training grant is dated: one
		// more than the 6 in force.
		self::updateShips(self::version('trainingDays', 4, 'Capacitación', ['days' => 7, 'unit' => 'corridos'], self::$open . '-01-01'));

		$after = self::ocs(self::$officer, 'GET', self::OFFERS)['data']['offers'];
		self::assertCount(count($before), $after, 'no offer opens');
		self::assertNotContains(['trainingDays', 4], array_map(static fn (array $version): array => [$version['rule'], $version['version']], $after[0]['versions']));
		self::assertSame([$before[0]['from'], $before[0]['versions']], [$after[0]['from'], $after[0]['versions']], 'the open offer is as it was');
	}

	/**
	 * Acts out an app update that ships these Rule versions besides the ones the app ships: the
	 * seed gains them, and the upgrade's repair steps load it.
	 *
	 * @param array<string, mixed> ...$versions
	 */
	private static function updateShips(array ...$versions): void {
		$seed = json_decode(self::$shipped, true, flags: JSON_THROW_ON_ERROR);
		file_put_contents(self::SEED, json_encode([...$seed, ...$versions], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		self::occ('maintenance:repair');
	}

	/** @return array<string, mixed> Training counted in días corridos from today */
	private static function trainingInDiasCorridos(): array {
		return self::version('trainingDays', 2, 'Capacitación', ['days' => 5, 'unit' => 'corridos'], self::today());
	}

	/** @return array<string, mixed> 7 Administrative days from 1 January this year */
	private static function sevenAdministrativeDays(): array {
		return self::version('administrativeDays', 2, 'Días administrativos', ['days' => 7, 'unit' => 'habiles'], self::thisYear() . '-01-01');
	}

	/** @return array<string, mixed> 6 Training days, in días corridos, from today */
	private static function sixTrainingDays(): array {
		return self::version('trainingDays', 3, 'Capacitación', ['days' => 6, 'unit' => 'corridos'], self::today());
	}

	/** @return array<string, mixed> 36 months of service before Annual leave, for those who start from 1 January this year */
	private static function thirtySixMonthsBeforeAnnualLeave(): array {
		return self::version('annualLeaveEligibility', 2, 'Feriado legal: meses de servicio', ['months' => 36], self::$closed . '-01-01');
	}

	/**
	 * @param array<string, mixed> $value
	 * @return array<string, mixed> a Rule version as the seed ships one
	 */
	private static function version(string $rule, int $version, string $title, array $value, string $from): array {
		return ['rule' => $rule, 'version' => $version, 'title' => $title, 'summary' => 'Versión de prueba.', 'value' => $value,
			'basis' => 'Ley de prueba', 'from' => $from, 'establishmentRule' => false];
	}

	/**
	 * @param array<string, mixed> $change
	 * @return array{string, string} a fresh account whose record HR completes, with these fields changed, and the run-unique name it shows
	 */
	private static function named(string $name, array $change = []): array {
		$uid = self::person();
		self::completes(self::$officer, $uid, $change);
		$shown = $name . ' ' . bin2hex(random_bytes(2));
		// NC 34's occ has no user:modify: the person sets their own name, as in their personal settings.
		self::assertSame(200, self::ocs($uid, 'PUT', "/cloud/users/$uid", ['key' => 'displayname', 'value' => $shown])['status']);
		return [$uid, $shown];
	}

	/** @return array<string, mixed> one line of the Recount offer's Recount in the open year */
	private static function line(string $uid, string $name, string $leaveType, string $title, int $days): array {
		return ['uid' => $uid, 'name' => $name, 'year' => self::$open, 'leaveType' => $leaveType, 'leaveTypeTitle' => $title, 'measure' => 'days', 'days' => $days, 'closed' => false];
	}

	/** @return list<array<string, mixed>> the Recount offer's Recount lines of one person, as HR reads them */
	private static function recountOf(int $id, string $uid): array {
		$answer = self::ocs(self::$officer, 'GET', self::OFFERS . "/$id/recount");
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return array_values(array_filter($answer['data']['recount'], static fn (array $line): bool => $line['uid'] === $uid));
	}

	/** @return list<array{string, ?string}> each settled Recount offer's state and reason, newest first */
	private static function history(): array {
		$settled = array_filter(self::ocs(self::$officer, 'GET', self::OFFERS)['data']['offers'], static fn (array $offer): bool => $offer['state'] !== 'open');
		return array_values(array_map(static fn (array $offer): array => [$offer['state'], $offer['reason']], $settled));
	}

	/**
	 * @param array<string, mixed> $offer
	 * @return array<string, mixed> the Recount offer without its id and the time each version was loaded, which must be a past Unix time
	 */
	private static function withoutLoadedAt(array $offer): array {
		foreach ($offer['versions'] as $i => $version) {
			self::assertLessThanOrEqual(time(), $version['loadedAt']);
			unset($offer['versions'][$i]['loadedAt']);
		}
		unset($offer['id']);
		return $offer;
	}
}
