<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\WorkingDays;

use DateTimeImmutable;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Holiday;
use OCA\RecursosHumanos\Db\HolidayMapper;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\FilesystemTornDownEvent;

/**
 * WorkingDays (recursos-humanos#1, Modules): the Public holidays, and the count of a date range
 * in días hábiles or días corridos.
 *
 * - **The national list ships with the app**, one seed file per year (`seeds/holidays-<year>.json`,
 *   as Estadística ships its Metas); a later year arrives as another file in an update. The
 *   holiday refresh adds the online list's late additions, and HR the regional and local days
 *   (PublicHolidays), kept in the database beside the seed files.
 * - **A year has a list once it has national days**, shipped or from the holiday refresh; a
 *   range in días hábiles is counted only within years that have one: without the year's
 *   holidays, the count would be wrong and nothing would say so. Días corridos need no list.
 * - **A count writes nothing**: it is the preview «Nueva solicitud» shows as the dates change.
 * - **A skipped day keeps its reason**: a Saturday or Sunday is skipped as the weekend, with the
 *   holiday's name, scope and source when it is one too; a weekday holiday is skipped as the
 *   holiday.
 *
 * @psalm-import-type RecursosHumanosCount from ResponseDefinitions
 * @psalm-import-type RecursosHumanosHoliday from ResponseDefinitions
 * @psalm-import-type RecursosHumanosSkippedDay from ResponseDefinitions
 */
class WorkingDays {
	private const SEEDS = __DIR__ . '/../../seeds';
	private const WEEKEND = 'weekend';
	private const HOLIDAY = 'holiday';

	private const UNIT = 'Elige cómo se cuentan los días: hábiles o corridos.';
	private const NO_LIST = 'Todavía no está la lista de días feriados de %d.';

	/** @var array<int, array<string, RecursosHumanosHoliday>|null> each year read so far: its holidays by date, or null for no list */
	private array $lists = [];

	public function __construct(
		private HolidayMapper $holidays,
		IEventDispatcher $events,
	) {
		// A worker's next background job reads the lists again (RuleBook::__construct).
		$events->addListener(FilesystemTornDownEvent::class, $this->forget(...));
	}

	/**
	 * The year's Public holidays, by date: the shipped list, the holiday refresh's additions and
	 * the regional and local days.
	 *
	 * @return list<RecursosHumanosHoliday>
	 * @throws DoesNotExistException the app has no list for that year
	 */
	public function holidays(int $year): array {
		return array_values($this->listOf($year) ?? throw new DoesNotExistException(sprintf(self::NO_LIST, $year)));
	}

	/** The year's lists are read again on the next count: the list changed. */
	public function forget(): void {
		$this->lists = [];
	}

	/** @return RecursosHumanosHoliday a holiday the list gained after the release */
	public static function view(Holiday $holiday): array {
		return ['date' => $holiday->getHolidayOn(), 'name' => $holiday->getName(), 'scope' => $holiday->getScope(), 'source' => $holiday->getSource(), 'id' => $holiday->getId()];
	}

	/**
	 * The days $from to $to count, both included, and the days they skip, in total and per year.
	 *
	 * @return RecursosHumanosCount
	 * @throws Refused
	 */
	public function count(string $from, string $to, string $unit): array {
		[$first, $last] = Day::range($from, $to);
		$unit = Unit::tryFrom($unit) ?? throw new Refused(self::UNIT);
		$years = [];
		for ($year = (int)$first->format('Y'); $year <= (int)$last->format('Y'); $year++) {
			if ($unit === Unit::Habiles && $this->listOf($year) === null) {
				throw new Refused(sprintf(self::NO_LIST, $year));
			}
			$years[$year] = 0.0;
		}

		$counted = [];
		$skipped = [];
		for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
			$skip = $this->skipped($day, $unit);
			if ($skip !== null) {
				$skipped[] = $skip;
				continue;
			}
			$counted[] = $day->format('Y-m-d');
			$years[(int)$day->format('Y')]++;
		}
		return [
			'days' => (float)count($counted),
			'counted' => $counted,
			'skipped' => $skipped,
			'years' => array_map(static fn (int $year, float $days): array => ['year' => $year, 'days' => $days], array_keys($years), $years),
		];
	}

	/**
	 * The day on which $days days in $unit, counted from $from, run out: the last day of a Leave
	 * type that lasts that long.
	 *
	 * @throws Refused a malformed day or unit, or, in días hábiles, a year with no Public holiday list
	 */
	public function end(string $from, int $days, string $unit): string {
		$day = Day::of($from, Day::FROM);
		$unit = Unit::tryFrom($unit) ?? throw new Refused(self::UNIT);
		for ($left = $days; ; $day = $day->modify('+1 day')) {
			if ($unit === Unit::Habiles && $this->listOf((int)$day->format('Y')) === null) {
				throw new Refused(sprintf(self::NO_LIST, (int)$day->format('Y')));
			}
			if ($this->skipped($day, $unit) === null && --$left <= 0) {
				return $day->format('Y-m-d');
			}
		}
	}

	/** @return RecursosHumanosSkippedDay|null why $day does not count in $unit; null when it counts */
	private function skipped(DateTimeImmutable $day, Unit $unit): ?array {
		if ($unit !== Unit::Habiles) {
			return null;
		}
		$date = $day->format('Y-m-d');
		$holiday = $this->listOf((int)$day->format('Y'))[$date] ?? null;
		$weekend = (int)$day->format('N') >= 6;
		return $weekend || $holiday !== null
			? ['date' => $date, 'reason' => $weekend ? self::WEEKEND : self::HOLIDAY, 'name' => $holiday['name'] ?? null, 'scope' => $holiday['scope'] ?? null, 'source' => $holiday['source'] ?? null]
			: null;
	}

	/** @return array<string, RecursosHumanosHoliday>|null the year's holidays by date, or null when it has no national day */
	private function listOf(int $year): ?array {
		if (!array_key_exists($year, $this->lists)) {
			$list = [];
			$file = sprintf('%s/holidays-%d.json', self::SEEDS, $year);
			foreach (is_file($file) ? json_decode((string)file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [] as $shipped) {
				$list[$shipped['date']] = ['date' => $shipped['date'], 'name' => $shipped['name'], 'scope' => Scope::National->value, 'source' => Source::Shipped->value, 'id' => null];
			}
			$national = $list !== [];
			foreach ($this->holidays->ofYear($year) as $holiday) {
				$national = $national || $holiday->getScope() === Scope::National->value;
				$list[$holiday->getHolidayOn()] ??= self::view($holiday);
			}
			ksort($list);
			$this->lists[$year] = $national ? $list : null;
		}
		return $this->lists[$year];
	}
}
