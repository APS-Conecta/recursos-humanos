<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * The Cartola de días (recursos-humanos#124): a person's days of one year as a PDF, which whoever
 * reads their record downloads. Its text is read out of the PDF as a PDF reader extracts it.
 */
class StatementsTest extends SeamTestCase {
	private const ESTABLISHMENT = 'CESFAM Las Araucarias';
	private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

	private static string $officer;
	private static string $officerName;
	private static string $member;
	private static string $group;
	private static int $year;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		self::$officerName = self::renames(self::$officer, 'Encargada Paz');
		self::$group = self::group('vista-general');
		self::$member = self::person();
		self::joins(self::$member, self::$group);
		self::assertSame(200, self::ocs(self::administrator(), 'POST', self::OVERVIEW_GROUPS, ['groups' => [self::$group]])['status']);
		self::$year = self::thisYear();
		self::occ('config:app:set', 'recursos_humanos', 'establishment', '--value', self::ESTABLISHMENT);
		self::assertSame(201, self::ocs(self::$officer, 'POST', self::APP . '/settings/delegation', ['number' => '124', 'date' => self::$year . '-01-01'])['status']);
	}

	public static function tearDownAfterClass(): void {
		self::occ('group:delete', self::$group);
		self::occ('config:app:delete', 'recursos_humanos', 'establishment');
		parent::tearDownAfterClass();
	}

	public function testWhoeverReadsTheRecordDownloadsItsCartolaAndNobodyElse(): void {
		$jefatura = self::person();
		$standIn = self::person();
		$staff = self::person();
		self::completes(self::$officer, $jefatura);
		self::completes(self::$officer, $staff, ['jefatura' => $jefatura]);
		$today = self::today();
		self::assertSame(201, self::names(self::$officer, $jefatura, ['standIn' => $standIn, 'from' => $today, 'to' => $today])['status']);
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['uid' => $staff, 'from' => $today, 'to' => $today])['status']);

		foreach ([$staff, $jefatura, $standIn, self::$officer, self::$member] as $reader) {
			$download = self::download($reader, self::path($staff));
			self::assertSame([200, 'application/pdf'], [$download['status'], $download['type']], $reader);
			self::assertStringNotContainsStringIgnoringCase('licencia', self::pdfText($download['body']), 'a Sick leave writes no Movement');
		}
		$noPerson = [404, ['message' => 'No encontramos a esa persona.']];
		self::assertSame($noPerson, self::answer(self::ocs(self::person(), 'GET', self::path($staff))), 'not theirs to read');
		self::assertSame($noPerson, self::answer(self::ocs($staff, 'GET', self::path($jefatura))), 'the team reads no Jefatura');
		self::assertSame($noPerson, self::answer(self::ocs(self::$officer, 'GET', self::path(self::nobody()))));
	}

	public function testTheCartolaCarriesTheYearsBalancesAvailableMovementsAndThePrintDate(): void {
		$jefatura = self::person();
		$staff = self::person();
		$name = self::renames($staff, 'Rosa Elena Fuentes');
		self::completes(self::$officer, $staff, ['jefatura' => $jefatura]);
		self::correct($staff, self::$year, -0.5, 'Medio día tomado en papel');
		// Approved and not Registered: in flight, so off Available and not off the Balance.
		self::approved($jefatura, $staff, 'administrativeDay', self::march(2, 0), self::march(2, 0));
		// A day of a Registered Request that becomes a Public holiday writes a holidayReturn Movement.
		[$from, $to] = [self::weekdayOf('october', 1, 0), self::weekdayOf('october', 1, 4)];
		self::approvedAndRegistered(self::$officer, $jefatura, $staff, 'annualLeave', $from, $to);
		$holiday = self::ocs(self::$officer, 'POST', self::APP . '/holidays',
			['date' => self::freeDay(self::$officer, $from, $to), 'name' => 'Aniversario comunal', 'scope' => 'local']);
		self::assertSame(201, $holiday['status'], json_encode($holiday['data']));
		// Next year's days, as `occ recursos_humanos:grants` writes them on 1 January.
		$next = self::$year + 1;
		self::occ('recursos_humanos:grants', "--date=$next-01-01");

		$before = self::today();
		$download = self::download($staff, self::path($staff));
		$text = self::pdfText($download['body']);
		$printed = [self::written($before), self::written(self::today())];
		// The holiday list is every test's: taken off again before any assertion can stop this one.
		self::assertSame(200, self::ocs(self::$officer, 'POST', self::APP . "/holidays/{$holiday['data']['holiday']['id']}/removal")['status']);

		self::assertSame(200, $download['status'], $download['body']);
		foreach ([
			self::ESTABLISHMENT, 'Cartola de días ' . self::$year, 'Nombre ' . $name,
			'Tipo de permiso Periodo Saldo Disponible',
			// Ley 19.378 art. 59 grants six Administrative days a year: the correction takes half, the Request in flight one.
			sprintf('Días administrativos %d 5,5 días hábiles 4,5 días hábiles', self::$year),
			sprintf('Movimientos de %d', self::$year),
			sprintf('Corrección Días administrativos %d −0,5 días hábiles %s · Medio día tomado en papel', self::$year, self::$officerName),
			sprintf('Concesión anual Días administrativos %d +6 días hábiles Automático (la app)', self::$year),
			'Devolución por feriado Feriado legal',
		] as $line) {
			self::assertStringContainsString($line, $text);
		}
		self::assertMatchesRegularExpression('/Emitida el (' . implode('|', $printed) . ')$/', $text, 'the print date closes it');
		self::assertStringNotContainsString('Ajuste por día feriado', $text);
		// The Cartola has no number of its own; a Movement's reason names its Request's folio.
		self::assertStringNotContainsString('Folio', (string)strstr($text, 'Movimientos de', true));
		foreach (['RUT', 'Jefatura directa', 'Director/a', 'Funcionario/a'] as $absent) {
			self::assertStringNotContainsString($absent, $text);
		}
		self::assertStringNotContainsString("Días administrativos $next", $text, 'next year is not on this year\'s');
	}

	public function testAPastYearsCartolaCarriesThatYearsBalancesAndMovements(): void {
		$staff = self::staff(self::$officer);
		// Two years back, not one: any Movement dated last year makes YearCloseTest's close of last year write.
		$past = self::$year - 2;
		// That year's grants, as `occ recursos_humanos:grants` wrote them then.
		self::occ('recursos_humanos:grants', "--date=$past-01-01");
		self::correct($staff, $past, 2.0, 'Saldo que traía en papel');

		$text = self::pdfText(self::download($staff, self::path($staff) . "?year=$past")['body']);

		self::assertStringContainsString("Cartola de días $past", $text);
		// Six granted and two corrected.
		self::assertStringContainsString("Días administrativos $past 8 días hábiles 8 días hábiles", $text);
		self::assertStringContainsString("Concesión anual Días administrativos $past +6 días hábiles", $text);
		self::assertStringNotContainsString('Saldo que traía en papel', $text, 'written this year, so this year lists it');
		self::assertStringNotContainsString('Días administrativos ' . self::$year, $text, 'this year is not that year');
		self::assertStringContainsString('Saldo que traía en papel', self::pdfText(self::download($staff, self::path($staff))['body']));
	}

	public function testAYearBeforeTheStartDatesOrAfterThisYearIsRefused(): void {
		$staff = self::staff(self::$officer);
		// staff() starts them on 2019-03-04.
		$refused = [422, ['message' => sprintf('Elige un año desde 2019 hasta %d.', self::$year)]];

		foreach ([2018, self::$year + 1] as $year) {
			self::assertSame($refused, self::answer(self::ocs($staff, 'GET', self::path($staff) . "?year=$year")), "$year");
		}
		foreach ([2019, self::$year] as $year) {
			self::assertSame(200, self::download($staff, self::path($staff) . "?year=$year")['status'], "$year");
		}
		// The start date's year has no Movement.
		$first = self::pdfText(self::download($staff, self::path($staff) . '?year=2019')['body']);
		self::assertStringContainsString('Movimientos de 2019 Sin movimientos.', $first);
	}

	private static function path(string $uid): string {
		return self::APP . "/people/$uid/cartola";
	}

	private static function correct(string $uid, int $period, float $days, string $reason): void {
		$written = self::ocs(self::$officer, 'POST', self::APP . "/people/$uid/corrections",
			['leaveType' => 'administrativeDay', 'period' => $period, 'days' => $days, 'reason' => $reason]);
		self::assertSame(201, $written['status'], json_encode($written['data']));
	}

	/** A YYYY-MM-DD day as the Cartola writes it: «9 de marzo de 2027». */
	private static function written(string $day): string {
		return sprintf('%d de %s de %s', (int)substr($day, 8), self::MONTHS[(int)substr($day, 5, 2) - 1], substr($day, 0, 4));
	}
}
