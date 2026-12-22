<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Dashboard;

use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\People\People;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\Requests\RequestState;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IURLGenerator;

/**
 * The «Mis días» Dashboard widget (IntraVox#34), all of it the viewer's own: their next Registered
 * absence, this year's Available days of each of their Leave types, then their later Registered
 * absences, soonest first.
 */
class MyDaysWidget implements IAPIWidgetV2, IIconWidget {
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

	public function getIconUrl(): string {
		return $this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg'));
	}

	public function getUrl(): string {
		return $this->link('mis-dias');
	}

	public function load(): void {
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$registered = array_filter($this->requests->ofTeamMember($userId, $userId)['absences'],
			static fn (array $line): bool => $line['state'] === RequestState::Registered->value);
		$absences = array_values(array_map(fn (array $line): WidgetItem => new WidgetItem('Ausencia',
			ucfirst(Spanish::range($line['from'], $line['to'])) . ' · ' . $line['leaveTypeTitle'],
			$this->link('mis-solicitudes'), $this->getIconUrl(), 'request-' . $line['id']), $registered));
		$balances = array_map(fn (array $balance): WidgetItem => new WidgetItem($balance['leaveTypeTitle'],
			sprintf('Disponible: %s de %s', Spanish::number($balance['available']),
				Spanish::quantity($balance['granted'], Measure::from($balance['measure']), Unit::from($balance['unit']))),
			$this->getUrl(), $this->getIconUrl(), $balance['leaveType']), $this->people->mine($userId)['days']['balances'] ?? []);
		// The next absence leads, so that a short list, such as IntraVox's three items, still shows it.
		$items = [...array_slice($absences, 0, 1), ...$balances, ...array_slice($absences, 1)];
		return new WidgetItems(array_slice($items, 0, $limit), 'No tienes saldos ni próximas ausencias.');
	}

	private function link(string $page): string {
		return $this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index') . '#' . $page;
	}
}
