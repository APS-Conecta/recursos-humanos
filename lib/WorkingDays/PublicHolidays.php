<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\WorkingDays;

use Exception;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Audit;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Holiday;
use OCA\RecursosHumanos\Db\HolidayMapper;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\Spanish;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use RuntimeException;

/**
 * The changes to the Public holiday list (recursos-humanos#1, WorkingDays; stories 63, 64, 78),
 * each followed at once by the holiday Recount of the Requests that cover the day.
 *
 * - **HR adds and removes the regional and local days** of a year that has a list; a day that
 *   already is a holiday is refused. Only a regional or local day HR added is removed, and its
 *   row stays.
 * - **The holiday refresh** reads the online list of one year in one call (it allows 5 requests
 *   per 10 s) and adds, as national days, those the list lacks; a day it lists that HR added
 *   becomes national, with no Recount. It removes none. A failed read keeps the list as it was
 *   and leaves the warning «Ajustes» shows until a refresh works.
 * - **When it runs** (recursos-humanos#1, Limits): its first run after install, each 1 December
 *   and 2 January, and weekly in December and January; in December it reads the next year's list.
 *
 * @psalm-import-type RecursosHumanosHoliday from ResponseDefinitions
 * @psalm-import-type RecursosHumanosHolidayRefresh from ResponseDefinitions
 */
class PublicHolidays {
	/** The app config key that may point the holiday refresh at another copy of the online list, with %d for the year. */
	public const SOURCE_KEY = 'holiday_source';
	private const SOURCE = 'https://api.boostr.cl/holidays/%d.json';
	private const CHECKED = 'holiday_checked_on';
	private const FAILED = 'holiday_failed_on';
	/** The online list's answer, at most: a year's list is a few kilobytes. */
	private const MAX_BYTES = 262_144;
	private const TIMEOUT = 10;
	/** A holiday's name, in characters: the width of rh_holidays.name. */
	private const NAME_LENGTH = 100;

	private const NOT_HR = 'Solo Recursos Humanos cambia los días feriados.';
	private const DAY = 'Elige el día feriado.';
	private const SCOPE = 'Elige si el día feriado es regional o local: los nacionales vienen con la aplicación.';
	private const NAME = 'Escribe el nombre del día feriado.';
	private const TAKEN = 'El %s ya es día feriado: %s.';
	private const NO_HOLIDAY = 'No encontramos ese día feriado.';
	private const NOT_REMOVABLE = 'Solo se quitan los días feriados regionales y locales que agregó Recursos Humanos.';
	private const UNREADABLE = 'The online Public holiday list for %d could not be read: %s';

	public function __construct(
		private HolidayMapper $holidays,
		private WorkingDays $workingDays,
		private Requests $requests,
		private Access $access,
		private IClientService $clients,
		private IAppConfig $config,
		private ITimeFactory $time,
		private Audit $audit,
	) {
	}

	/**
	 * «Agregar día feriado»: an HR officer adds a regional or local day, and the Requests that
	 * cover it are recounted.
	 *
	 * @return array{holiday: RecursosHumanosHoliday, recounted: int}
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws Refused a malformed day, scope or name, a year with no list, or a day that already is a holiday
	 */
	public function add(string $viewer, string $date, string $name, string $scope): array {
		$this->hr($viewer);
		$day = Day::of($date, self::DAY)->format('Y-m-d');
		$scope = Scope::tryFrom($scope);
		if ($scope === null || $scope === Scope::National) {
			throw new Refused(self::SCOPE);
		}
		$name = trim($name);
		if ($name === '') {
			throw new Refused(self::NAME);
		}
		if (mb_strlen($name) > self::NAME_LENGTH) {
			throw new Refused(sprintf(Refused::LONG_NAME, self::NAME_LENGTH));
		}
		$this->refuseTaken($day);
		$holiday = $this->holiday($day, $name, $scope, Source::Hr, $viewer);
		try {
			$recounted = $this->requests->recount($day, fn () => $this->holidays->insert($holiday), $viewer, $name);
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			// Another officer added the day at the same moment.
			$this->workingDays->forget();
			$this->refuseTaken($day);
			throw $e;
		}
		$this->audit->log('Public holiday %d added', $holiday->getId());
		return ['holiday' => WorkingDays::view($holiday), 'recounted' => $recounted];
	}

	/**
	 * «Quitar»: an HR officer removes a regional or local day they or another officer added, and
	 * the Requests that cover it are recounted.
	 *
	 * @return array{recounted: int}
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such holiday in the list
	 * @throws Refused a national day
	 */
	public function remove(string $viewer, int $id): array {
		$this->hr($viewer);
		// Read for its day, which the Recount locks the covering Requests by; read again under its lock below.
		$found = $this->holidays->active($id) ?? throw new DoesNotExistException(self::NO_HOLIDAY);
		if ($found->getSource() !== Source::Hr->value) {
			throw new Refused(self::NOT_REMOVABLE);
		}
		$recounted = $this->requests->recount($found->getHolidayOn(), function () use ($id, $viewer): void {
			$holiday = $this->holidays->active($id, true) ?? throw new DoesNotExistException(self::NO_HOLIDAY);
			$holiday->setActiveOn(null);
			$holiday->setRemovedBy($viewer);
			$holiday->setRemovedAt($this->time->getTime());
			$this->holidays->update($holiday);
		}, $viewer, null);
		$this->audit->log('Public holiday %d removed', $id);
		return ['recounted' => $recounted];
	}

	/**
	 * The holiday refresh for $year: one call to the online list, whose days the year's list lacks
	 * are added as national ones, each with its holiday Recount; a listed day HR added becomes a
	 * national one with source online.
	 *
	 * @return int the holidays added
	 * @throws RuntimeException the online list could not be read; the warning is left for HR
	 */
	public function refresh(int $year): int {
		$today = Day::today($this->time);
		try {
			$online = $this->read($year);
		} catch (Exception $e) {
			$this->config->setValueString(Application::APP_ID, self::FAILED, $today);
			throw new RuntimeException(sprintf(self::UNREADABLE, $year, $e->getMessage()), 0, $e);
		}
		$this->config->setValueString(Application::APP_ID, self::CHECKED, $today);
		$this->config->deleteKey(Application::APP_ID, self::FAILED);

		try {
			$listed = array_column($this->workingDays->holidays($year), null, 'date');
		} catch (DoesNotExistException) {
			$listed = [];
		}
		// A day HR added that the online list has becomes a national one, which HR cannot remove;
		// the Requests already skip it, so no Recount.
		foreach (array_intersect_key($listed, $online) as $listedDay) {
			$holiday = $listedDay['source'] === Source::Hr->value ? $this->holidays->active((int)$listedDay['id']) : null;
			if ($holiday !== null) {
				$holiday->setScope(Scope::National->value);
				$holiday->setSource(Source::Online->value);
				$holiday->setAddedBy(null);
				$this->holidays->update($holiday);
				$this->workingDays->forget();
			}
		}
		$added = 0;
		foreach (array_diff_key($online, $listed) as $day => $name) {
			$holiday = $this->holiday($day, $name, Scope::National, Source::Online, null);
			try {
				$this->requests->recount($day, fn () => $this->holidays->insert($holiday), null, $name);
				$added++;
			} catch (DbException $e) {
				// HR or another run added the day at the same moment.
				if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
			}
		}
		return $added;
	}

	/**
	 * The year the holiday refresh reads on $today, or null when it does not run: its first run,
	 * 1 December and 2 January unless it already ran that day, and in December and January once
	 * a week has passed since it last ran. In December, the next year's list.
	 */
	public function due(string $today): ?int {
		$state = $this->state();
		$last = max((string)$state['checkedOn'], (string)$state['failedOn']);
		$monthDay = substr($today, 5);
		$season = in_array(substr($monthDay, 0, 2), ['12', '01'], true);
		$runs = $last === ''
			|| ($last < $today && in_array($monthDay, ['12-01', '01-02'], true))
			|| ($season && $last <= Day::after($today, -7));
		return $runs ? Day::year($today) + ($monthDay >= '12-01' ? 1 : 0) : null;
	}

	/** @return RecursosHumanosHolidayRefresh the last day the holiday refresh read the online list, and the day it last failed, since then */
	public function state(): array {
		$checked = $this->config->getValueString(Application::APP_ID, self::CHECKED);
		$failed = $this->config->getValueString(Application::APP_ID, self::FAILED);
		return ['checkedOn' => $checked === '' ? null : $checked, 'failedOn' => $failed === '' ? null : $failed];
	}

	/**
	 * The online list of $year, names by day: every entry a real day of $year with a name of 1 to
	 * NAME_LENGTH characters, or none at all.
	 *
	 * @return array<string, string>
	 * @throws Exception the call failed, or the answer is not that list
	 */
	private function read(int $year): array {
		$source = sprintf($this->config->getValueString(Application::APP_ID, self::SOURCE_KEY, self::SOURCE), $year);
		$body = (string)$this->clients->newClient()->get($source, ['timeout' => self::TIMEOUT, 'headers' => ['Accept' => 'application/json']])->getBody();
		if (strlen($body) > self::MAX_BYTES) {
			throw new RuntimeException(sprintf('the answer is above %d bytes', self::MAX_BYTES));
		}
		$answer = json_decode($body, true);
		$entries = is_array($answer) && ($answer['status'] ?? null) === 'success' ? $answer['data'] ?? null : null;
		if (!is_array($entries) || $entries === [] || !array_is_list($entries)) {
			throw new RuntimeException('the answer is not a list of holidays');
		}
		$days = [];
		foreach ($entries as $n => $entry) {
			$date = is_array($entry) && is_string($entry['date'] ?? null) ? $entry['date'] : '';
			$name = is_array($entry) && is_string($entry['title'] ?? null) ? trim($entry['title']) : '';
			try {
				$day = Day::of($date, '')->format('Y-m-d');
			} catch (Refused) {
				$day = '';
			}
			if ($day === '' || Day::year($day) !== $year || $name === '' || mb_strlen($name) > self::NAME_LENGTH) {
				throw new RuntimeException(sprintf('entry %d is not a holiday of %d with a name of at most %d characters', $n + 1, $year, self::NAME_LENGTH));
			}
			$days[$day] = $name;
		}
		return $days;
	}

	/** @throws Refused the year has no list, or $day already is a holiday in it */
	private function refuseTaken(string $day): void {
		try {
			$listed = array_column($this->workingDays->holidays(Day::year($day)), 'name', 'date');
		} catch (DoesNotExistException $e) {
			throw new Refused($e->getMessage());
		}
		if (isset($listed[$day])) {
			throw new Refused(sprintf(self::TAKEN, Spanish::day($day), $listed[$day]));
		}
	}

	/** A new holiday on $day, in the list, not yet written. */
	private function holiday(string $day, string $name, Scope $scope, Source $source, ?string $addedBy): Holiday {
		$holiday = new Holiday();
		$holiday->setHolidayOn($day);
		$holiday->setActiveOn($day);
		$holiday->setName($name);
		$holiday->setScope($scope->value);
		$holiday->setSource($source->value);
		$holiday->setAddedBy($addedBy);
		$holiday->setAddedAt($this->time->getTime());
		return $holiday;
	}

	/** @throws Forbidden */
	private function hr(string $viewer): void {
		if (!$this->access->writes($viewer)) {
			throw new Forbidden(self::NOT_HR);
		}
	}
}
