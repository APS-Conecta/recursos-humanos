<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Notification;

use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Requests\Capacity;
use OCA\RecursosHumanos\Requests\Notices;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Writes the app's notifications in Spanish, in tú, as the screens do (the app has no translation
 * layer): «Ana pide feriado legal», «Pedro aprobó tu solicitud», «Ana desistió de su solicitud».
 * Each opens the page it is about.
 */
class Notifier implements INotifier {
	public function __construct(
		private IURLGenerator $urls,
		private RuleBook $rules,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'Recursos Humanos';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		$about = $notification->getSubjectParameters();
		if ($notification->getApp() === Application::APP_ID && $notification->getSubject() === Notices::STAND_IN) {
			return $this->parsed($notification, sprintf('Te nombraron subrogante de %s', $about['jefatura']),
				sprintf('%s: las solicitudes de su equipo llegan a tu «Por decidir».', ucfirst(Spanish::range((string)$about['from'], (string)$about['to']))), 'por-decidir');
		}
		$type = $notification->getApp() === Application::APP_ID ? $this->rules->leaveType((string)($about['leaveType'] ?? '')) : null;
		if ($type === null) {
			throw new UnknownNotificationException();
		}
		$range = Spanish::range((string)$about['from'], (string)$about['to']);
		$what = sprintf('%s, %s', $type->title(), $range);
		[$subject, $message, $page] = match ($notification->getSubject()) {
			Notices::ASKED => [
				sprintf('%s pide %s', $about['name'], mb_strtolower($type->title())),
				sprintf('%s · %s', ucfirst($range), Spanish::quantity((float)$about['days'], $type->measure(), Unit::from((string)$about['unit']))),
				'por-decidir',
			],
			Notices::APPROVED => [
				sprintf('%s aprobó tu solicitud', $about['name']),
				sprintf('%s, %s. Falta que Recursos Humanos la registre.', $what, Capacity::from((string)$about['capacity'])->phrase($about['standsInFor'] ?? null)),
				'mis-solicitudes',
			],
			Notices::REJECTED => [
				sprintf('%s rechazó tu solicitud', $about['name']),
				sprintf('%s: «%s»', $what, $about['reason']),
				'mis-solicitudes',
			],
			Notices::REGISTERED => [
				sprintf('%s registró tu solicitud', $about['name']),
				sprintf('%s, folio %s. Ya se descontó de tu saldo.', $what, $about['folio']),
				'mis-solicitudes',
			],
			Notices::EXTERNAL => [
				sprintf('%s pide %s', $about['name'], mb_strtolower($type->title())),
				sprintf('%s · %s. Su decisión es externa: regístrala con el documento en «Por registrar».', ucfirst($range), Spanish::quantity((float)$about['days'], $type->measure(), Unit::from((string)$about['unit']))),
				'por-registrar',
			],
			Notices::WITHDRAWN => [
				sprintf('%s desistió de su solicitud', $about['name']),
				sprintf('%s. Ya no tienes que decidirla.', $what),
				'por-decidir',
			],
			Notices::CANCELLATION_ASKED => [
				sprintf('%s pide anular su solicitud', $about['name']),
				sprintf('%s. Confirma o no la anulación en «Por decidir».', $what),
				'por-decidir',
			],
			Notices::CANCELLATION_NOT_CONFIRMED => [
				sprintf('%s no confirmó la anulación de tu solicitud', $about['name']),
				sprintf('%s: «%s»', $what, $about['reason']),
				'mis-solicitudes',
			],
			Notices::INFORMED => [
				sprintf('%s informa una ausencia', $about['name']),
				sprintf('%s. Toma conocimiento en «Por decidir».', ucfirst($range)),
				'por-decidir',
			],
			Notices::CANCELLED => [
				sprintf('%s registró la anulación de tu solicitud', $about['name']),
				sprintf('%s: los días vuelven a tu disponible.', $what),
				'mis-solicitudes',
			],
			default => throw new UnknownNotificationException(),
		};
		return $this->parsed($notification, $subject, $message, $page);
	}

	/** The notification as a person reads it, opening $page of the app. */
	private function parsed(INotification $notification, string $subject, string $message, string $page): INotification {
		return $notification
			->setParsedSubject($subject)
			->setParsedMessage($message)
			->setLink($this->urls->linkToRouteAbsolute(Application::APP_ID . '.page.index') . '#' . $page)
			->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
	}
}
