<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

/** A Leave type (CONTEXT.md): a Legal leave type the app ships, or a Local leave type HR adds. */
interface LeaveType {
	/** Its API value. */
	public function id(): string;

	/** How a person reads it. */
	public function title(): string;

	/** Whether its days come off a Balance that its yearly grant fills (ADR 0001). */
	public function keepsBalance(): bool;

	/** Whether its rule sets how many days it lasts, so the app finds its last day from the first. */
	public function fixedLength(): bool;

	/**
	 * The rules a Request of this type is counted with (ADR 0002): the one that grants it and
	 * says its unit, and any its submission is checked against.
	 *
	 * @return list<string>
	 */
	public function countedWith(): array;

	/** The rule that grants it or sets its days, whose value also says how its days count. */
	public function rule(): string;

	/** Whether its quantities are days or hours. */
	public function measure(): Measure;

	/** Whether its Requests go to a decider; one that needs none goes straight to «Por registrar». */
	public function needsApproval(): bool;
}
