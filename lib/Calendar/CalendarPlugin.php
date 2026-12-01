<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Calendar;

use OCA\DAV\CalDAV\Integration\ExternalCalendar;
use OCA\DAV\CalDAV\Integration\ICalendarProvider;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\AppInfo\Application;

/**
 * The dav app's calendar plugin (info.xml, sabre calendar-plugins), as Deck shows its boards in
 * Calendar: it puts the Absences calendar in the calendar home of each account that opens it
 * (Access::opensAbsencesCalendar), and in no other.
 */
class CalendarPlugin implements ICalendarProvider {
	private const USERS = 'principals/users/';

	public function __construct(
		private Access $access,
		private AbsenceEvents $events,
	) {
	}

	public function getAppId(): string {
		return Application::APP_ID;
	}

	public function fetchAllForCalendarHome(string $principalUri): array {
		return $this->opens($principalUri) ? [new AbsencesCalendar($this->events, $principalUri)] : [];
	}

	public function hasCalendarInCalendarHome(string $principalUri, string $calendarUri): bool {
		return $calendarUri === AbsenceEvents::URI && $this->opens($principalUri);
	}

	public function getCalendarInCalendarHome(string $principalUri, string $calendarUri): ?ExternalCalendar {
		return $this->hasCalendarInCalendarHome($principalUri, $calendarUri) ? new AbsencesCalendar($this->events, $principalUri) : null;
	}

	/** Whether the principal is an account that opens the Absences calendar. */
	private function opens(string $principalUri): bool {
		return str_starts_with($principalUri, self::USERS) && $this->access->opensAbsencesCalendar(substr($principalUri, strlen(self::USERS)));
	}
}
