<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A person's ask for days of one Leave type (CONTEXT.md, Request): the range, the days it counts
 * and its state. Its steps live in the trail table.
 *
 * @method string getUid()
 * @method void setUid(string $uid)
 * @method string getLeaveType()
 * @method void setLeaveType(string $leaveType)
 * @method string getStartsOn()
 * @method void setStartsOn(string $startsOn)
 * @method string getEndsOn()
 * @method void setEndsOn(string $endsOn)
 * @method float getDays()
 * @method void setDays(float $days)
 * @method string getState()
 * @method void setState(string $state)
 * @method string|null getComment()
 * @method void setComment(?string $comment)
 * @method string getRuleVersions()
 * @method void setRuleVersions(string $ruleVersions)
 * @method float|null getAdjustedDays()
 * @method void setAdjustedDays(?float $adjustedDays)
 * @method int|null getFolio()
 * @method void setFolio(?int $folio)
 * @method string getKind()
 * @method void setKind(string $kind)
 * @method string|null getHalf()
 * @method void setHalf(?string $half)
 * @method string|null getCancellation()
 * @method void setCancellation(?string $cancellation)
 * @method string|null getRelationship()
 * @method void setRelationship(?string $relationship)
 * @method string|null getEnteredBy()
 * @method void setEnteredBy(?string $enteredBy)
 * @method bool|null getLate()
 * @method void setLate(bool $late)
 * @method string|null getDocumentNumber()
 * @method void setDocumentNumber(?string $documentNumber)
 * @method string|null getDocumentDate()
 * @method void setDocumentDate(?string $documentDate)
 * @method string|null getGivenNames()
 * @method void setGivenNames(string $givenNames)
 * @method string|null getSurnames()
 * @method void setSurnames(string $surnames)
 */
class Request extends Entity {
	protected ?string $uid = null;
	protected ?string $leaveType = null;
	/** Y-m-d, both counted. */
	protected ?string $startsOn = null;
	protected ?string $endsOn = null;
	protected ?float $days = null;
	protected ?string $state = null;
	protected ?string $comment = null;
	/** JSON [{rule, version}]. */
	protected ?string $ruleVersions = null;
	/** The days HR set for shift staff; null keeps the app's count, $days. */
	protected ?float $adjustedDays = null;
	/** The Receipt folio, given on registration. */
	protected ?int $folio = null;
	/** A RequestKind: days of a Leave type, or an Accumulation. */
	protected ?string $kind = null;
	/** A Half for a half day; null for whole days. */
	protected ?string $half = null;
	/** Where its Cancellation is, a CancellationState; null while nobody asked for one. */
	protected ?string $cancellation = null;
	/** A bereavement's Relationship; null for every other Leave type. */
	protected ?string $relationship = null;
	/** The HR officer or Jefatura who entered it for the person; null when the person asked. */
	protected ?string $enteredBy = null;
	/** «Ingresada después»: its first day had passed when it was asked. */
	protected ?bool $late = null;
	/** The outside document a Director's Request is registered with: its number and Y-m-d date; null for any other. */
	protected ?string $documentNumber = null;
	protected ?string $documentDate = null;
	/** The written signature: the nombres and apellidos whoever entered it wrote; null on a Request made without one. */
	protected ?string $givenNames = null;
	protected ?string $surnames = null;

	public function __construct() {
		$this->addType('days', 'float');
		$this->addType('adjustedDays', 'float');
		$this->addType('folio', 'integer');
		$this->addType('late', 'boolean');
	}

	/** @return list<array{rule: string, version: int}> */
	public function cited(): array {
		return json_decode((string)$this->ruleVersions, true, flags: JSON_THROW_ON_ERROR);
	}
}
