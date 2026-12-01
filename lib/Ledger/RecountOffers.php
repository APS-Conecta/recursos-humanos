<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Ledger;

use APS\Common\Text;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Audit;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\MovementMapper;
use OCA\RecursosHumanos\Db\RecountOffer;
use OCA\RecursosHumanos\Db\RecountOfferMapper;
use OCA\RecursosHumanos\Db\RuleVersion;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Reason;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\Requests\Notices;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * The Recount offers (recursos-humanos#47; ADR 0002): an app update that loads a Rule version
 * dated on or before today offers HR the Recount from that date (Recount::late).
 *
 * - **One open Recount offer**: a later late version joins it, and it then starts at the
 *   earliest date. With none open, late versions open one only when their Recount changes a
 *   Balance, and every HR officer is notified once.
 * - **HR only** sees the Recount offers and settles the open one: confirming writes each
 *   difference with HR's reason (Recount::write) and notifies nobody; dismissing keeps the reason
 *   and writes nothing. A version loaded after that opens a new Recount offer from its own date.
 *
 * @psalm-import-type RecursosHumanosRecountOffer from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRecountOfferLine from ResponseDefinitions
 */
class RecountOffers {
	use TTransactional;

	private const NOT_HR = 'Solo Recursos Humanos ve y resuelve el recálculo por normativa con fecha pasada.';
	private const NO_OFFER = 'No encontramos ese recálculo.';
	private const SETTLED = 'Este recálculo ya se resolvió.';
	private const NO_REASON = 'Escribe el motivo: queda en el historial de «Normativa».';
	private const RECOUNT = 'Recálculo por normativa con fecha pasada: %s';

	public function __construct(
		private RecountOfferMapper $offers,
		private MovementMapper $movements,
		private Recount $recount,
		private RuleBook $rules,
		private Access $access,
		private Accounts $accounts,
		private Notices $notices,
		private Audit $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/**
	 * After an app update loaded $loaded: those dated on or before today are late, and join the
	 * open Recount offer or open a new one.
	 *
	 * @param list<RuleVersion> $loaded
	 */
	public function loaded(array $loaded): void {
		$today = Day::today($this->time);
		$late = array_values(array_filter($loaded, static fn (RuleVersion $version): bool => $version->getStartsOn() <= $today));
		if ($late === []) {
			return;
		}
		$at = $this->time->getTime();
		$last = $this->movements->lastId();
		$covered = array_map(static fn (RuleVersion $version): array => ['rule' => $version->getRuleId(), 'version' => $version->getVersion(), 'loadedAt' => $at,
			'lastMovementId' => $last], $late);
		$from = min(array_map(static fn (RuleVersion $version): string => $version->getStartsOn(), $late));
		$opened = $this->atomic(function () use ($covered, $from): ?RecountOffer {
			$offer = $this->offers->lockOpen();
			if ($offer !== null) {
				$offer->setStartsOn(min($offer->getStartsOn(), $from));
				$offer->setVersions(json_encode([...$offer->covered(), ...$covered], JSON_THROW_ON_ERROR));
				$this->offers->update($offer);
				return null;
			}
			if ($this->changes($from, $covered) === []) {
				return null;
			}
			$offer = new RecountOffer();
			$offer->setStartsOn($from);
			$offer->setVersions(json_encode($covered, JSON_THROW_ON_ERROR));
			$offer->setState(RecountOffer::OPEN);
			return $this->offers->insert($offer);
		}, $this->db);
		if ($opened !== null) {
			$this->notices->recountOffered($opened->getId(), $opened->getStartsOn(), $this->access->hrOfficers());
			$this->audit->log('Recount offer %d opened', $opened->getId());
		}
	}

	/**
	 * «Ajustes › Normativa»: every Recount offer, newest first.
	 *
	 * @return list<RecursosHumanosRecountOffer>
	 * @throws Forbidden the viewer is not an HR officer
	 */
	public function all(string $viewer): array {
		$this->hr($viewer);
		return array_map($this->view(...), $this->offers->all());
	}

	/**
	 * The open Recount offer's Recount, by person, then year, then Leave type; nothing is written.
	 *
	 * @return list<RecursosHumanosRecountOfferLine>
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such Recount offer
	 * @throws Refused the Recount offer is settled
	 */
	public function preview(string $viewer, int $id): array {
		$this->hr($viewer);
		$offer = $this->offers->byId($id) ?? throw new DoesNotExistException(self::NO_OFFER);
		if ($offer->getState() !== RecountOffer::OPEN) {
			throw new Refused(self::SETTLED);
		}
		$lines = [];
		foreach ($this->changes($offer->getStartsOn(), $offer->covered()) as $uid => $changes) {
			$name = $this->accounts->name($uid);
			foreach ($changes as $line) {
				$lines[] = ['uid' => $uid, 'name' => $name] + $line;
			}
		}
		usort($lines, static fn (array $a, array $b): int => strcmp(Text::fold($a['name']), Text::fold($b['name'])) ?: strcmp($a['uid'], $b['uid']));
		return $lines;
	}

	/**
	 * HR confirms the open Recount offer: each difference of its Recount is written with HR's
	 * reason, and nobody is notified.
	 *
	 * @return RecursosHumanosRecountOffer
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such Recount offer
	 * @throws Refused the Recount offer is settled, or no reason
	 */
	public function confirm(string $viewer, int $id, string $reason): array {
		$offer = $this->settle($viewer, $id, $reason, RecountOffer::CONFIRMED, function (RecountOffer $offer, string $reason) use ($viewer): void {
			foreach ($this->recount->late($offer->getStartsOn(), $offer->covered()) as $uid => $days) {
				$this->recount->write($viewer, $uid, $days, sprintf(self::RECOUNT, $reason));
			}
		});
		$this->audit->log('Recount offer %d confirmed', $id);
		return $this->view($offer);
	}

	/**
	 * HR dismisses the open Recount offer: the reason is kept, and nothing is written.
	 *
	 * @return RecursosHumanosRecountOffer
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such Recount offer
	 * @throws Refused the Recount offer is settled, or no reason
	 */
	public function dismiss(string $viewer, int $id, string $reason): array {
		$offer = $this->settle($viewer, $id, $reason, RecountOffer::DISMISSED, static function (): void {
		});
		$this->audit->log('Recount offer %d dismissed', $id);
		return $this->view($offer);
	}

	/**
	 * Settles the open Recount offer as $state, after $write, with the viewer and their reason.
	 *
	 * @param callable(RecountOffer, string): void $write
	 */
	private function settle(string $viewer, int $id, string $reason, string $state, callable $write): RecountOffer {
		return $this->atomic(function () use ($viewer, $id, $reason, $state, $write): RecountOffer {
			// The row lock makes a second HR officer, or an update's late version, wait, and then find it settled.
			$offer = $this->offers->lock($id);
			$this->hr($viewer);
			if ($offer === null) {
				throw new DoesNotExistException(self::NO_OFFER);
			}
			if ($offer->getState() !== RecountOffer::OPEN) {
				throw new Refused(self::SETTLED);
			}
			$reason = Reason::required($reason, self::NO_REASON);
			$write($offer, $reason);
			$offer->setState($state);
			$offer->setReason($reason);
			$offer->setSettledBy($viewer);
			$offer->setSettledAt($this->time->getTime());
			return $this->offers->update($offer);
		}, $this->db);
	}

	/**
	 * @param list<array{rule: string, version: int, loadedAt: int, lastMovementId: int}> $covered
	 * @return array<string, non-empty-list<array<string, mixed>>> each person's Recount lines, by uid, those without one left out
	 */
	private function changes(string $from, array $covered): array {
		$changes = [];
		foreach ($this->recount->late($from, $covered) as $uid => $days) {
			$lines = $this->recount->lines($days);
			if ($lines !== []) {
				$changes[$uid] = $lines;
			}
		}
		return $changes;
	}

	/** @return RecursosHumanosRecountOffer */
	private function view(RecountOffer $offer): array {
		$by = $offer->getSettledBy();
		return [
			'id' => $offer->getId(),
			'from' => $offer->getStartsOn(),
			'versions' => array_map(fn (array $covered): array => [
				'rule' => $covered['rule'],
				'version' => $covered['version'],
				'title' => $this->rules->title($covered['rule'], $covered['version']),
				'from' => (string)$this->rules->version($covered['rule'], $covered['version'])?->getStartsOn(),
				'loadedAt' => $covered['loadedAt'],
			], $offer->covered()),
			'state' => $offer->getState(),
			'reason' => $offer->getReason(),
			'settledBy' => $by === null ? null : $this->accounts->view($by),
			'settledAt' => $offer->getSettledAt(),
		];
	}

	/** @throws Forbidden */
	private function hr(string $viewer): void {
		if (!$this->access->writes($viewer)) {
			throw new Forbidden(self::NOT_HR);
		}
	}
}
