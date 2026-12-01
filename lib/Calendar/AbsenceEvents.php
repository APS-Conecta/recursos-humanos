<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Calendar;

use DateTimeImmutable;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Db\Request;
use OCA\RecursosHumanos\Db\RequestMapper;
use OCA\RecursosHumanos\Ledger\Absence;
use OCA\RecursosHumanos\Requests\RequestKind;
use OCA\RecursosHumanos\Requests\RequestState;
use OCP\Calendar\ICalendar;
use OCP\Constants;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;

/**
 * The events of the Absences calendar «Ausencias del personal» (recursos-humanos#22, story 38):
 * one whole-day event per Registered absence, a Request of days of any Leave type, titled
 * «Nombre – Ausente» and nothing more, so a Sick leave looks like any absence. Its one reader is
 * AbsencesCalendar, through the dav app's AppCalendar, which takes each search result as a
 * VEVENT component; it is never registered with the calendar manager, whose readers take arrays.
 */
class AbsenceEvents implements ICalendar {
	public const URI = 'absences';
	private const TITLE = 'Ausencias del personal';
	private const ABSENT = '%s – ' . Absence::ABSENT_TITLE;
	/** The id comes before a suffix, so one event's UID is never part of another's: AppCalendar finds an event by a UID that contains the one asked. */
	private const UID = 'absence-%d@recursos_humanos';

	public function __construct(
		private RequestMapper $requests,
		private Accounts $accounts,
	) {
	}

	public function getKey(): string {
		return 'recursos_humanos-' . self::URI;
	}

	public function getUri(): string {
		return self::URI;
	}

	public function getDisplayName(): string {
		return self::TITLE;
	}

	public function getDisplayColor(): ?string {
		return null;
	}

	/**
	 * The events whose $searchProperties contain $pattern, ignoring case; every event for an empty
	 * pattern. AppCalendar passes no option, limit or offset.
	 *
	 * @param list<string> $searchProperties
	 * @return list<VEvent>
	 */
	public function search(string $pattern, array $searchProperties = [], array $options = [], ?int $limit = null, ?int $offset = null): array {
		$events = [];
		foreach ($this->requests->inStates([RequestState::Registered->value]) as $request) {
			if ($request->getKind() !== RequestKind::Leave->value) {
				continue;
			}
			$event = $this->event($request);
			if ($pattern === '' || array_filter($searchProperties,
				static fn (string $property): bool => isset($event->{$property}) && mb_stripos((string)$event->{$property}, $pattern) !== false) !== []) {
				$events[] = $event;
			}
		}
		return $events;
	}

	public function getPermissions(): int {
		return Constants::PERMISSION_READ;
	}

	public function isDeleted(): bool {
		return false;
	}

	/** The Request as a whole-day event from its first day to its last: iCalendar's DTEND is the day after. */
	private function event(Request $request): VEvent {
		$event = (new VCalendar())->add('VEVENT', [
			'UID' => sprintf(self::UID, $request->getId()),
			'SUMMARY' => sprintf(self::ABSENT, $this->accounts->name($request->getUid())),
		]);
		$event->add('DTSTART', str_replace('-', '', $request->getStartsOn()), ['VALUE' => 'DATE']);
		$event->add('DTEND', (new DateTimeImmutable($request->getEndsOn()))->modify('+1 day')->format('Ymd'), ['VALUE' => 'DATE']);
		return $event;
	}
}
