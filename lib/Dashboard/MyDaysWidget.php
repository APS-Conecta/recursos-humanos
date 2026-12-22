<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Dashboard;

use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\People\People;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IURLGenerator;

/** The «Mis días» Dashboard widget (IntraVox#34): this year's Available days of each of the viewer's own Leave types. */
class MyDaysWidget implements IAPIWidgetV2 {
	public function __construct(
		private People $people,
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

	public function getUrl(): string {
		return $this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index') . '#mis-dias';
	}

	public function load(): void {
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$items = array_map(fn (array $balance): WidgetItem => new WidgetItem($balance['leaveTypeTitle'],
			sprintf('Disponible: %s de %s', Spanish::number($balance['available']),
				Spanish::quantity($balance['granted'], Measure::from($balance['measure']), Unit::from($balance['unit']))),
			$this->getUrl(), sinceId: $balance['leaveType']), $this->people->mine($userId)['days']['balances'] ?? []);
		return new WidgetItems(array_slice($items, 0, $limit), 'No tienes saldos.');
	}
}
