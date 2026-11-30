<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use OCA\RecursosHumanos\Db\RuleVersion;
use OCA\RecursosHumanos\ResponseDefinitions;

/**
 * A Local leave type (CONTEXT.md; recursos-humanos#11): one the establishment grants on its own
 * terms, which an HR officer adds. Its terms are dated Rule versions of its own rule, whose id is
 * also its API value (ADR 0002): each version holds its name, measure, unit, days or hours per
 * year, whether it allows half days, lapses at Year close and needs approval. It keeps a Balance
 * that its yearly grant fills.
 *
 * @psalm-import-type RecursosHumanosLocalLeaveType from ResponseDefinitions
 */
final class LocalLeaveType implements LeaveType {
	/** The start of every Local leave type's id: «local-» and a number. */
	public const PREFIX = 'local-';

	/** The number in a Local leave type's id, after «local-». */
	public static function numberOf(string $id): int {
		return (int)substr($id, strlen(self::PREFIX));
	}

	/**
	 * @param list<RuleVersion> $versions its rule's versions, oldest first
	 */
	public function __construct(
		private readonly array $versions,
	) {
	}

	public function id(): string {
		return $this->versions[0]->getRuleId();
	}

	public function title(): string {
		return $this->latest()->getTitle();
	}

	public function keepsBalance(): bool {
		return true;
	}

	public function fixedLength(): bool {
		return false;
	}

	public function countedWith(): array {
		return [$this->id()];
	}

	public function rule(): string {
		return $this->id();
	}

	public function measure(): Measure {
		return Measure::from($this->latest()->value()['measure']);
	}

	public function needsApproval(): bool {
		return $this->latest()->value()['needsApproval'] === true;
	}

	/** Whether its unused days lapse at Year close; otherwise the Year close carries them over. */
	public function lapses(): bool {
		return $this->latest()->value()['lapses'] === true;
	}

	/** The day its first version takes effect, before which it grants nothing. */
	public function since(): string {
		return $this->versions[0]->getStartsOn();
	}

	/** Its newest version: the terms every version shares come from it. */
	public function latest(): RuleVersion {
		return $this->versions[count($this->versions) - 1];
	}

	/**
	 * @param RuleVersion $inForce the version in force today
	 * @return RecursosHumanosLocalLeaveType
	 */
	public function view(RuleVersion $inForce): array {
		$terms = $this->latest()->value();
		return [
			'id' => $this->id(),
			'name' => $this->title(),
			'measure' => $terms['measure'],
			'unit' => $terms['unit'],
			'perYear' => (float)$inForce->value()['perYear'],
			'halfDays' => $terms['halfDays'] === true,
			'lapses' => $this->lapses(),
			'needsApproval' => $terms['needsApproval'] === true,
			'versions' => array_map(static fn (RuleVersion $version): array => [
				'version' => $version->getVersion(),
				'perYear' => (float)$version->value()['perYear'],
				'from' => $version->getStartsOn(),
			], $this->versions),
		];
	}
}
