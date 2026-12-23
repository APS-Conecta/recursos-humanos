<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Dashboard;

use APS\Common\Text;
use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\People\People;
use OCA\RecursosHumanos\Requests\Deciders;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\Requests\RequestState;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IURLGenerator;

/**
 * The «Mis días» Dashboard widget (IntraVox#34): for a Jefatura or a Stand-in, first the Requests
 * waiting for their decision and who in their team is absent today; then, of the viewer's own, their
 * next coming absence, this year's Available days of each of their Leave types and their later
 * coming absences, soonest first; a coming absence is a Registered one or an acknowledged Absence
 * notice (recursos-humanos#106). Its «Pedir días» button opens the request form.
 */
class MyDaysWidget implements IAPIWidgetV2, IIconWidget, IButtonWidget {
	public function __construct(
		private People $people,
		private Requests $requests,
		private Deciders $deciders,
		private ITimeFactory $time,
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

	public function getWidgetButtons(string $userId): array {
		return [new WidgetButton(WidgetButton::TYPE_NEW, $this->link('pedir-dias'), 'Pedir días')];
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$coming = array_filter($this->requests->ofTeamMember($userId, $userId)['absences'],
			static fn (array $line): bool => in_array($line['state'], [RequestState::Registered->value, RequestState::Acknowledged->value], true));
		$absences = array_values(array_map(fn (array $line): WidgetItem => new WidgetItem('Ausencia',
			ucfirst(Spanish::range($line['from'], $line['to'])) . ' · ' . $line['leaveTypeTitle'],
			$this->link('mis-solicitudes'), $this->getIconUrl(), 'request-' . $line['id']), $coming));
		$balances = array_map(fn (array $balance): WidgetItem => new WidgetItem($balance['leaveTypeTitle'],
			sprintf('Disponible: %s de %s', Spanish::number($balance['available']),
				Spanish::quantity($balance['granted'], Measure::from($balance['measure']), Unit::from($balance['unit']))),
			$this->getUrl(), $this->getIconUrl(), $balance['leaveType']), $this->people->mine($userId)['days']['balances'] ?? []);
		// The next absence leads the viewer's own, so that a short list, such as IntraVox's three items, still shows it.
		$items = [...$this->decisions($userId), ...$this->awayToday($userId), ...array_slice($absences, 0, 1), ...$balances, ...array_slice($absences, 1)];
		return new WidgetItems(array_slice($items, 0, $limit), 'No tienes saldos ni próximas ausencias.');
	}

	/** @return list<WidgetItem> the Requests waiting for the viewer's decision, oldest first, named as «Por decidir» names them */
	private function decisions(string $userId): array {
		return array_map(fn (array $request): WidgetItem => new WidgetItem('Por decidir: ' . $request['person']['name'],
			($request['cancellation'] === 'asked' ? 'Anulación · ' : '') . ($request['kind'] === 'accumulation'
				? sprintf('Acumulación del feriado legal %d', Day::year($request['to']))
				: $request['leaveTypeTitle'] . ' · ' . Spanish::range($request['from'], $request['to'])),
			$this->link('por-decidir'), $this->getIconUrl(), 'decision-' . $request['id']), $this->requests->toDecide($userId)['requests']);
	}

	/** @return list<WidgetItem> the viewer's team members absent today, one each, with their dates only, by name */
	private function awayToday(string $userId): array {
		$today = Day::today($this->time);
		$items = [];
		foreach ($this->deciders->team($userId) as $person) {
			foreach ($this->requests->ofTeamMember($userId, $person->getUid())['absences'] as $line) {
				if ($line['from'] <= $today) {
					$items[] = new WidgetItem('Ausente hoy: ' . $line['person']['name'], ucfirst(Spanish::range($line['from'], $line['to'])),
						$this->link('mi-equipo'), $this->getIconUrl(), 'away-' . $line['id']);
					break;
				}
			}
		}
		usort($items, static fn (WidgetItem $a, WidgetItem $b): int => strcmp(Text::fold($a->getTitle()), Text::fold($b->getTitle())));
		return $items;
	}

	private function link(string $page): string {
		return $this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index') . '#' . $page;
	}
}
