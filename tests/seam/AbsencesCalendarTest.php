<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use DOMDocument;
use DOMXPath;

/**
 * The Absences calendar «Ausencias del personal» (recursos-humanos#22, story 38), read over
 * CalDAV as the Calendar app reads it: open only to the Jefaturas (cat-jefaturas) and the
 * Dirección, read-only, with one event per Registered absence titled «Nombre – Ausente», a Sick
 * leave like any other, and never its reader's busy time.
 */
class AbsencesCalendarTest extends SeamTestCase {
	private const TITLE = 'Ausencias del personal';
	private const QUERY = '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-data/></d:prop>'
		. '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"/></c:comp-filter></c:filter></c:calendar-query>';

	private static string $officer;
	private static string $director;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		self::$director = self::person();
		self::joins(self::$director, 'role-director-cesfam');
	}

	public function testAJefaturaAndTheDirectorateReadEachRegisteredAbsenceAsTheNameAndAusente(): void {
		$jefatura = self::person();
		self::joins($jefatura, 'cat-jefaturas');
		$subdirector = self::person();
		self::joins($subdirector, 'role-subdirector-jefe-tecnico');
		[$away, $sick, $approved, $asking] = [self::staff(self::$officer), self::person(), self::staff(self::$officer), self::staff(self::$officer)];
		[$awayName, $sickName] = ['Ana Fuentes ' . bin2hex(random_bytes(2)), 'Rosa Medina ' . bin2hex(random_bytes(2))];
		self::occ('user:setting', $away, 'settings', 'display_name', $awayName);
		self::occ('user:setting', $sick, 'settings', 'display_name', $sickName);
		$sickRut = self::completes(self::$officer, $sick);
		self::approvedAndRegistered(self::$officer, self::$director, $away, 'administrativeDay', self::march(1, 0), self::march(1, 0));
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['rut' => $sickRut, 'from' => self::march(1, 1), 'to' => self::march(1, 2)])['status']);
		self::approved(self::$director, $approved, 'administrativeDay', self::march(1, 3), self::march(1, 3));
		self::assertSame(201, self::asks($asking, 'administrativeDay', self::march(1, 4), self::march(1, 4))['status']);

		foreach ([$jefatura, self::$director, $subdirector] as $viewer) {
			$calendar = self::absencesCalendar($viewer);
			self::assertNotNull($calendar, 'a Jefatura, the Director and the Subdirector find «Ausencias del personal» in their calendars');
			$events = self::events($viewer, $calendar);
			self::assertSame([["$awayName – Ausente", self::compact(self::march(1, 0)), self::compact(self::march(1, 1))],
				["$sickName – Ausente", self::compact(self::march(1, 1)), self::compact(self::march(1, 3))]],
				array_values(array_filter(self::lines($events), static fn (array $line): bool => in_array(explode(' – ', $line[0])[0], [$awayName, $sickName, $approved, $asking], true))),
				'one whole-day event per Registered absence, the name and «Ausente»: not an approved or a pending Request');
			foreach (['sickLeave', 'Licencia', 'administrativeDay', 'administrativo'] as $reason) {
				self::assertStringNotContainsString($reason, $events, 'never the reason, a Sick leave like any absence');
			}
		}
		foreach (array_filter(self::objects($jefatura, $calendar), static fn (string $text): bool => str_contains($text, "$awayName – ") || str_contains($text, "$sickName – ")) as $href => $text) {
			$event = self::caldav($jefatura, 'GET', substr($href, strlen(self::href($jefatura, ''))));
			self::assertSame([200, self::lines($text)], [$event['status'], self::lines($event['body'])], 'each event opens alone at its address');
		}
	}

	public function testAPlainStaffMemberAndHrAloneDoNotFindIt(): void {
		$jefatura = self::person();
		self::joins($jefatura, 'cat-jefaturas');
		$calendar = self::absencesCalendar($jefatura);
		self::assertNotNull($calendar);
		$staff = self::staff(self::$officer);

		foreach ([$staff, self::$officer] as $viewer) {
			self::assertNull(self::absencesCalendar($viewer), 'not in their calendars');
			self::assertSame(404, self::caldav($viewer, 'REPORT', $calendar, self::QUERY)['status'], 'nor at its address in their calendar home');
		}
	}

	public function testItIsReadOnlyAndTransparentToItsReadersBusyTime(): void {
		$jefatura = self::person();
		self::joins($jefatura, 'cat-jefaturas');
		$sick = self::person();
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['rut' => self::completes(self::$officer, $sick), 'from' => self::march(2, 0), 'to' => self::march(2, 0)])['status']);
		self::assertSame(404, self::ocs($sick, 'GET', '/apps/dav/api/v1/outOfOffice/' . rawurlencode($sick))['status'], 'no out-of-office is set for the person on Sick leave');
		$calendar = self::absencesCalendar($jefatura);
		self::assertNotNull($calendar);
		$before = self::lines(self::events($jefatura, $calendar));
		$event = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//seam//EN\r\nBEGIN:VEVENT\r\nUID:seam-event\r\nDTSTAMP:20260101T000000Z\r\n"
			. 'DTSTART;VALUE=DATE:' . self::compact(self::march(2, 1)) . "\r\nSUMMARY:Otra – Ausente\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

		self::assertSame(403, self::caldav($jefatura, 'PUT', $calendar . 'seam-event.ics', $event)['status'], 'nobody adds an event');
		self::assertSame(403, self::caldav($jefatura, 'DELETE', $calendar)['status'], 'nor deletes the calendar');
		self::assertSame($before, self::lines(self::events($jefatura, $calendar)), 'its events stay as they were');
		$transparency = self::caldav($jefatura, 'PROPFIND', $calendar,
			'<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:schedule-calendar-transp/></d:prop></d:propfind>');
		self::assertSame(207, $transparency['status']);
		self::assertSame(1, self::xpath($transparency['body'])->query('//d:response[d:href="' . self::href($jefatura, $calendar) . '"]//c:schedule-calendar-transp/c:transparent')->length,
			'its absences never make the Jefatura busy to a free-busy query');
	}

	/** @return string|null «Ausencias del personal»'s path in the viewer's calendar home, as the Calendar app lists it; null when it is not there */
	private static function absencesCalendar(string $viewer): ?string {
		$answer = self::caldav($viewer, 'PROPFIND', '', '<d:propfind xmlns:d="DAV:"><d:prop><d:displayname/></d:prop></d:propfind>');
		self::assertSame(207, $answer['status'], $answer['body']);
		$prefix = self::href($viewer, '');
		foreach (self::xpath($answer['body'])->query('//d:response[d:propstat/d:prop/d:displayname="' . self::TITLE . '"]/d:href') as $href) {
			return substr(rawurldecode($href->textContent), strlen(rawurldecode($prefix)));
		}
		return null;
	}

	/** The calendar's events, as one VCALENDAR text per event the viewer's calendar-query answers. */
	private static function events(string $viewer, string $calendar): string {
		return implode('', self::objects($viewer, $calendar));
	}

	/** @return array<string, string> each event's VCALENDAR text by its href, as the viewer's calendar-query answers them */
	private static function objects(string $viewer, string $calendar): array {
		$answer = self::caldav($viewer, 'REPORT', $calendar, self::QUERY);
		self::assertSame(207, $answer['status'], $answer['body']);
		$xpath = self::xpath($answer['body']);
		$objects = [];
		foreach ($xpath->query('//d:response') as $response) {
			$objects[rawurldecode($xpath->evaluate('string(d:href)', $response))] = str_replace("\r\n ", '', $xpath->evaluate('string(.//c:calendar-data)', $response));
		}
		return $objects;
	}

	/** @return list<array{string, string, string}> each VEVENT's title, first day and the day after its last, by first day */
	private static function lines(string $events): array {
		preg_match_all('/BEGIN:VEVENT\r?\n(.*?)END:VEVENT/s', $events, $blocks);
		$lines = array_map(static fn (string $block): array => [
			preg_match('/^SUMMARY:(.*?)\r?$/m', $block, $summary) ? $summary[1] : '',
			preg_match('/^DTSTART;VALUE=DATE:(\d{8})\r?$/m', $block, $start) ? $start[1] : '',
			preg_match('/^DTEND;VALUE=DATE:(\d{8})\r?$/m', $block, $end) ? $end[1] : '',
		], $blocks[1]);
		usort($lines, static fn (array $a, array $b): int => strcmp($a[1], $b[1]) ?: strcmp($a[0], $b[0]));
		return $lines;
	}

	/** A YYYY-MM-DD day as iCalendar writes a DATE. */
	private static function compact(string $day): string {
		return str_replace('-', '', $day);
	}

	/** The href a multistatus names a path of the viewer's calendar home by. */
	private static function href(string $viewer, string $path): string {
		return '/remote.php/dav/calendars/' . rawurlencode($viewer) . '/' . $path;
	}

	private static function xpath(string $xml): DOMXPath {
		$document = new DOMDocument();
		$document->loadXML($xml);
		$xpath = new DOMXPath($document);
		$xpath->registerNamespace('d', 'DAV:');
		$xpath->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
		return $xpath;
	}
}
