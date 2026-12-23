<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Statements;

use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Ledger\Ledger;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\People\People;
use OCA\RecursosHumanos\Receipts\Pdf;
use OCA\RecursosHumanos\Receipts\Receipts;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/**
 * Statements (recursos-humanos#111, Statements; #124): the Cartola de días, a PDF of a person's
 * days in one year, rendered from templates/cartola.php when it is asked for and filed nowhere.
 * Whoever reads the person's record downloads it, and it carries only what that record shows
 * (People::one): the establishment, the account's name, each Leave type's Balance and Available,
 * the Movements dated in the year and the day it is printed. This year's lists every open period up
 * to it, as the record does; an earlier year's, that year's period as it stands today.
 *
 * @psalm-import-type RecursosHumanosMovement from ResponseDefinitions
 */
class Statements {
	public const FILE = 'Cartola de días %d.pdf';
	private const YEAR = 'Elige un año desde %d hasta %d.';
	/** What each kind of Movement is called, as the screens write it (src/ledger.js). */
	private const KINDS = ['grant' => 'Concesión anual', 'serviceRise' => 'Concesión por años de servicio', 'use' => 'Uso',
		'cancellation' => 'Anulación', 'holidayReturn' => 'Ajuste por día feriado', 'initialLoad' => 'Carga inicial',
		'yearClose' => 'Cierre de año', 'correction' => 'Corrección'];

	public function __construct(
		private People $people,
		private Ledger $ledger,
		private Requests $requests,
		private RuleBook $rules,
		private Pdf $pdf,
		private IAppConfig $config,
		private ITimeFactory $time,
	) {
	}

	/**
	 * The person's Cartola de días of $year, this year when none is given, and its file name.
	 *
	 * @return array{string, string}
	 * @throws DoesNotExistException no record, or not the viewer's to read
	 * @throws Refused a year before the start date's or after this year
	 */
	public function cartola(string $viewer, string $uid, ?int $year): array {
		$record = $this->people->one($viewer, $uid);
		$today = Day::today($this->time);
		$first = Day::year($record['startDate']);
		$year ??= Day::year($today);
		if ($year < $first || $year > Day::year($today)) {
			throw new Refused(sprintf(self::YEAR, $first, Day::year($today)));
		}
		$balances = $year === Day::year($today)
			? array_filter($record['days']['periods'], static fn (array $balance): bool => $balance['period'] <= $year)
			: $this->ledger->balances($this->ledger->of($uid), $year, $this->requests->inFlight($uid)[$year] ?? []);
		$bytes = $this->pdf->render('cartola', [
			'establishment' => $this->config->getValueString(Application::APP_ID, Receipts::ESTABLISHMENT),
			'name' => $record['name'],
			'year' => $year,
			'balances' => array_map(static function (array $line): array {
				$quantity = static fn (float $quantity): string => Spanish::quantity($quantity, Measure::from($line['measure']), Unit::from($line['unit']));
				return ['type' => $line['leaveTypeTitle'], 'period' => $line['period'], 'balance' => $quantity($line['balance']), 'available' => $quantity($line['available'])];
			}, $balances),
			'movements' => array_map($this->movement(...), array_filter($record['movements'],
				static fn (array $movement): bool => Day::year($movement['date']) === $year)),
			'printed' => Spanish::day($today),
		]);
		return [$bytes, sprintf(self::FILE, $year)];
	}

	/**
	 * A Movement as the Cartola prints it, with its sign: +15, −0,5.
	 *
	 * @param RecursosHumanosMovement $movement
	 * @return array{date: string, kind: string, type: string, days: string, why: string}
	 */
	private function movement(array $movement): array {
		// A Movement's Leave type is one the Rule book has: the Ledger writes no other.
		$type = $this->rules->leaveType($movement['leaveType']);
		$quantity = $movement['quantity'];
		return [
			'date' => Spanish::day($movement['date']),
			'kind' => self::KINDS[$movement['kind']],
			'type' => sprintf('%s %d', $movement['leaveTypeTitle'], $movement['period']),
			'days' => ($quantity > 0 ? '+' : ($quantity < 0 ? '−' : ''))
				. Spanish::quantity(abs($quantity), $type->measure(), $this->ledger->unit($type, $movement['period'] . '-01-01')),
			'why' => sprintf('%s · %s', $movement['actor']['name'] ?? 'Automático (la app)', $movement['reason']),
		];
	}
}
