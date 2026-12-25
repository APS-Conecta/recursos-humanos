<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\RuleBook;

use APS\Common\Text;
use LogicException;
use OCA\RecursosHumanos\Db\RuleVersion;
use OCA\RecursosHumanos\Db\RuleVersionMapper;
use OCA\RecursosHumanos\Ledger\Absence;
use OCA\RecursosHumanos\Ledger\LeaveType;
use OCA\RecursosHumanos\Ledger\LegalLeaveType;
use OCA\RecursosHumanos\Ledger\LocalLeaveType;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCP\DB\Exception;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\FilesystemTornDownEvent;

/**
 * RuleBook (recursos-humanos#1, Modules): the law's numbers as dated Rule versions (ADR 0002).
 *
 * - **They arrive only with app updates**: `seeds/rule-versions.json` is loaded on install and
 *   upgrade (LoadRuleVersions). A new law is a new version with its own date; one dated on or
 *   before the day it loads is late, and may open a Recount offer from that date (RecountOffers).
 *   A shipped version's value, date and flag are fixed, since Movements cite it; an update may
 *   reword it only. It is never deleted.
 * - **The version in force on a day** is the latest that starts on or before it; a day before a
 *   rule's first version reads that first version, the oldest the app knows.
 * - **Establishment rules** (ADR 0005) are versions too, marked as the establishment's.
 * - **Local leave types** (recursos-humanos#11) are rules of their own, whose versions an HR
 *   officer adds (LocalLeaveTypes); load() never touches them.
 *
 * @psalm-import-type RecursosHumanosRuleVersion from ResponseDefinitions
 */
class RuleBook {
	public const ANNUAL_LEAVE_DAYS = 'annualLeaveDays';
	public const ANNUAL_LEAVE_ELIGIBILITY = 'annualLeaveEligibility';
	public const ADMINISTRATIVE_DAYS = 'administrativeDays';
	public const ADMINISTRATIVE_DAYS_MID_YEAR = 'administrativeDaysMidYear';
	public const TRAINING_DAYS = 'trainingDays';
	public const UNPAID_LEAVE_DAYS = 'unpaidLeaveDays';
	public const MARRIAGE_DAYS = 'marriageDays';
	public const BEREAVEMENT_DAYS = 'bereavementDays';
	public const BIRTH_DAYS = 'birthDays';
	public const ANNUAL_LEAVE_REJECTION = 'annualLeaveRejection';
	public const SHIFT_STAFF_COUNT = 'shiftStaffCount';
	public const ANNUAL_LEAVE_BLOCK = 'annualLeaveBlock';
	public const ANNUAL_LEAVE_ACCUMULATION = 'annualLeaveAccumulation';
	public const HALF_DAYS = 'halfDays';
	public const ABSENCE_NOTICE = 'absenceNotice';
	public const SICK_LEAVE_DAYS = 'sickLeaveDays';
	public const SICK_LEAVE_ANNUAL_LEAVE = 'sickLeaveAnnualLeave';
	public const STAND_IN_CHAIN = 'standInChain';

	private const SEED = __DIR__ . '/../../seeds/rule-versions.json';

	/** @var array<string, list<RuleVersion>>|null each rule's versions, oldest first, once read */
	private ?array $versions = null;

	public function __construct(
		private RuleVersionMapper $mapper,
		IEventDispatcher $events,
	) {
		// One process may run many background jobs. Nextcloud has no event for a job's start or end, but it
		// tears the file system down after each: the next job reads the rules again.
		$events->addListener(FilesystemTornDownEvent::class, function (): void {
			$this->versions = null;
		});
	}

	/**
	 * Writes the shipped versions: a new one is added whole; a known one takes only the file's
	 * words (title, summary, basis), never a new value, date or flag.
	 *
	 * @return list<RuleVersion> the versions that were new
	 */
	public function load(): array {
		$known = [];
		foreach ($this->mapper->all() as $version) {
			$known[$version->getRuleId() . '/' . $version->getVersion()] = $version;
		}
		$added = [];
		foreach (json_decode((string)file_get_contents(self::SEED), true, flags: JSON_THROW_ON_ERROR) as $shipped) {
			$version = $known[$shipped['rule'] . '/' . $shipped['version']] ?? null;
			if ($version === null) {
				$version = new RuleVersion();
				$version->setRuleId($shipped['rule']);
				$version->setVersion($shipped['version']);
				$version->setValue(json_encode($shipped['value'], JSON_THROW_ON_ERROR));
				$version->setStartsOn($shipped['from']);
				$version->setEstablishmentRule($shipped['establishmentRule']);
			}
			$version->setTitle($shipped['title']);
			$version->setSummary($shipped['summary']);
			$version->setBasis($shipped['basis']);
			if ($version->getId() === null) {
				$this->mapper->insert($version);
				$added[] = $version;
			} else {
				$this->mapper->update($version);
			}
		}
		$this->versions = null;
		return $added;
	}

	/** The version of $rule in force on $day. */
	public function at(string $rule, string $day): RuleVersion {
		$versions = $this->versions()[$rule] ?? throw new LogicException("The app ships no version of the rule $rule");
		$inForce = $versions[0];
		foreach ($versions as $version) {
			if ($version->getStartsOn() <= $day) {
				$inForce = $version;
			}
		}
		return $inForce;
	}

	/**
	 * What $read returns while the Rule book reads as if the versions $hidden were never loaded:
	 * the count before late Rule versions, which a Recount offer compares with the count now
	 * (Recount::late).
	 *
	 * @template T
	 * @param list<array{rule: string, version: int}> $hidden
	 * @param callable(): T $read
	 * @return T
	 */
	public function without(array $hidden, callable $read): mixed {
		$all = $this->versions();
		$keys = array_map(static fn (array $version): string => $version['rule'] . '/' . $version['version'], $hidden);
		$kept = [];
		foreach ($all as $rule => $versions) {
			$left = array_values(array_filter($versions, static fn (RuleVersion $version): bool => !in_array($rule . '/' . $version->getVersion(), $keys, true)));
			if ($left !== []) {
				$kept[$rule] = $left;
			}
		}
		$this->versions = $kept;
		try {
			return $read();
		} finally {
			$this->versions = $all;
		}
	}

	/** The title of one version, for a Movement that names it. */
	public function title(string $rule, int $version): string {
		return $this->version($rule, $version)?->getTitle() ?? $rule;
	}

	/** One version, as a Movement or a Request cites it; null when the app does not know it. */
	public function version(string $rule, int $version): ?RuleVersion {
		foreach ($this->versions()[$rule] ?? [] as $known) {
			if ($known->getVersion() === $version) {
				return $known;
			}
		}
		return null;
	}

	/** @return list<LeaveType> every Leave type: the Legal ones, then the Local ones, oldest first */
	public function leaveTypes(): array {
		return [...LegalLeaveType::cases(), ...$this->localLeaveTypes()];
	}

	/** The Leave type of an API value, an Absence's among them; null when the app knows none. */
	public function leaveType(string $id): ?LeaveType {
		if (!str_starts_with($id, LocalLeaveType::PREFIX)) {
			return LegalLeaveType::tryFrom($id) ?? Absence::tryFrom($id);
		}
		$versions = $this->versions()[$id] ?? null;
		return $versions === null ? null : new LocalLeaveType($versions);
	}

	/** @return list<LocalLeaveType> the Local leave types, oldest first */
	public function localLeaveTypes(): array {
		$local = array_filter($this->versions(), static fn (string $rule): bool => str_starts_with($rule, LocalLeaveType::PREFIX), ARRAY_FILTER_USE_KEY);
		uksort($local, static fn (string $a, string $b): int => LocalLeaveType::numberOf($a) <=> LocalLeaveType::numberOf($b));
		return array_values(array_map(static fn (array $versions): LocalLeaveType => new LocalLeaveType($versions), $local));
	}

	/**
	 * Writes a version a Local leave type's change adds.
	 *
	 * @throws Exception the rule already has that version
	 */
	public function add(RuleVersion $version): void {
		$this->versions = null;
		$this->mapper->insert($version);
	}

	/**
	 * Normativa: every version, by title, each rule's oldest first.
	 *
	 * @return list<RecursosHumanosRuleVersion>
	 */
	public function all(): array {
		$all = array_merge(...array_values($this->versions()));
		usort($all, static fn (RuleVersion $a, RuleVersion $b): int => strcmp(Text::fold($a->getTitle()), Text::fold($b->getTitle()))
			?: $a->getVersion() <=> $b->getVersion());
		return array_map(self::view(...), $all);
	}

	/** @return RecursosHumanosRuleVersion */
	public static function view(RuleVersion $version): array {
		return [
			'rule' => $version->getRuleId(),
			'version' => $version->getVersion(),
			'title' => $version->getTitle(),
			'summary' => $version->getSummary(),
			'basis' => $version->getBasis(),
			'from' => $version->getStartsOn(),
			'establishmentRule' => (bool)$version->getEstablishmentRule(),
		];
	}

	/** @return array<string, list<RuleVersion>> */
	private function versions(): array {
		if ($this->versions === null) {
			$this->versions = [];
			foreach ($this->mapper->all() as $version) {
				$this->versions[$version->getRuleId()][] = $version;
			}
		}
		return $this->versions;
	}
}
