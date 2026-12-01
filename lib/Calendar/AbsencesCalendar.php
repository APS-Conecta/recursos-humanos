<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Calendar;

use OCA\DAV\CalDAV\AppCalendar\AppCalendar;
use OCA\RecursosHumanos\AppInfo\Application;
use Sabre\CalDAV\Plugin;
use Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp;

/**
 * The Absences calendar «Ausencias del personal» in a reader's calendar home: the dav app's
 * read-only AppCalendar over AbsenceEvents, marked transparent, so the absences it shows never
 * count as its reader's busy time.
 */
class AbsencesCalendar extends AppCalendar {
	public function __construct(AbsenceEvents $events, string $principal) {
		parent::__construct(Application::APP_ID, $events, $principal);
	}

	/** @param list<string> $properties */
	public function getProperties($properties) {
		return parent::getProperties($properties)
			+ ['{' . Plugin::NS_CALDAV . '}schedule-calendar-transp' => new ScheduleCalendarTransp(ScheduleCalendarTransp::TRANSPARENT)];
	}
}
