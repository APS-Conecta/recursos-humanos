<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Dashboard;

use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\People\People;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IURLGenerator;

/**
 * The «Mis días» Dashboard widget (IntraVox#34), all of it the viewer's own: their next Registered
 * absences, soonest first, then this year's Available days of each of their Leave types.
 */
class MyDaysWidget implements IAPIWidgetV2 {
	public function __construct(
		private People $people,
		private Requests $requests,
		private IURLGenerator $url,
	) {
	}

	public function getId(): string {
		return 'recursos_humanos-mis-dias';
	}

	public function getTitle(): string {
		return 'Mis días';
	}

	public function getOrder(): int {
		return 30;
	}

	public function getIconClass(): string {
		return '';
	}

	public function getUrl(string $page = 'mis-dias'): string {
		return $this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index') . '#' . $page;
	}

	public function load(): void {
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$absences = array_filter($this->requests->ofTeamMember($userId, $userId)['absences'], static fn (array $line): bool => $line['state'] === 'registered');
		$absences = array_map(fn (array $line): WidgetItem => new WidgetItem('Ausencia ' . Spanish::range($line['from'], $line['to']),
			$line['leaveTypeTitle'], $this->getUrl('mis-solicitudes'), sinceId: 'request-' . $line['id']), $absences);
		$balances = array_map(fn (array $balance): WidgetItem => new WidgetItem($balance['leaveTypeTitle'],
			sprintf('Disponible: %s de %s', Spanish::number($balance['available']),
				Spanish::quantity($balance['granted'], Measure::from($balance['measure']), Unit::from($balance['unit']))),
			$this->getUrl(), sinceId: $balance['leaveType']), $this->people->mine($userId)['days']['balances'] ?? []);
		return new WidgetItems(array_slice([...$absences, ...$balances], 0, $limit), 'No tienes saldos ni ausencias próximas.');
	}
}
