<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Notification;

use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Ledger\LeaveType;
use OCA\RecursosHumanos\Ledger\LegalLeaveType;
use OCA\RecursosHumanos\Requests\Capacity;
use OCA\RecursosHumanos\Requests\Notices;
use OCA\RecursosHumanos\Requests\RequestKind;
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
		if ($notification->getApp() === Application::APP_ID && $notification->getSubject() === Notices::LAPSE) {
			return $this->lapse($notification, (int)$about['year'], $about['lapsing']);
		}
		if ($notification->getApp() === Application::APP_ID && $notification->getSubject() === Notices::RECOUNT_OFFER) {
			return $this->parsed($notification, 'Llegó normativa con fecha pasada',
				sprintf('Rige desde el %s. Revisa el recálculo en «Ajustes › Normativa»: nada se escribe hasta que lo confirmes.', Spanish::day((string)$about['from'])), 'ajustes');
		}
		$type = $notification->getApp() === Application::APP_ID ? $this->rules->leaveType((string)($about['leaveType'] ?? '')) : null;
		if ($type === null) {
			throw new UnknownNotificationException();
		}
		$range = Spanish::range((string)$about['from'], (string)$about['to']);
		// An Accumulation names its year, not a range; a notice without a kind is days of a Leave type.
		$year = Day::year((string)$about['to']);
		$accumulation = ($about['kind'] ?? null) === RequestKind::Accumulation->value;
		$what = $accumulation ? sprintf('Acumulación del feriado legal %d', $year) : sprintf('%s, %s', $type->title(), $range);
		[$subject, $message, $page] = match ($notification->getSubject()) {
			Notices::ASKED => $accumulation ? [
				sprintf('%s pide acumular su feriado legal %d', $about['name'], $year),
				sprintf('Feriado legal %d sin usar: %s', $year, Spanish::days((float)$about['days'], Unit::from((string)$about['unit']))),
				'por-decidir',
			] : [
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
				$accumulation ? sprintf('%s, folio %s. Al cierre del año, tu feriado legal %d sin usar pasa a %d.', $what, $about['folio'], $year, $year + 1)
					: sprintf('%s, folio %s. Ya se descontó de tu saldo.', $what, $about['folio']),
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
			Notices::REMIND_DECIDE => [
				sprintf('Recuerda: %s espera tu decisión', $about['name']),
				sprintf('%s. Espera tu decisión desde el %s.', $what, Spanish::day((string)$about['since'])),
				'por-decidir',
			],
			Notices::REMIND_REGISTER => [
				sprintf('Recuerda registrar la solicitud de %s', $about['name']),
				sprintf('%s. Espera su registro desde el %s.', $what, Spanish::day((string)$about['since'])),
				'por-registrar',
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
			Notices::RECOUNTED => [
				'Se recalculó tu solicitud',
				$this->recount($what, $about, $type, 'tu'),
				'mis-solicitudes',
			],
			Notices::RECOUNTED_FOR_HR => [
				sprintf('Se recalculó la solicitud de %s', $about['name']),
				$this->recount($what, $about, $type, 'su'),
				'personal',
			],
			default => throw new UnknownNotificationException(),
		};
		return $this->parsed($notification, $subject, $message, $page);
	}

	/**
	 * What a holiday Recount changed: «Feriado legal, del 19 al 23 de octubre de 2026: el 21 de
	 * octubre de 2026 es día feriado (Aniversario comunal). Ahora son 4 días hábiles, y tu saldo
	 * ya lo refleja.»
	 *
	 * @param array<string, mixed> $about
	 */
	private function recount(string $what, array $about, LeaveType $type, string $whose): string {
		$day = Spanish::day((string)$about['day']);
		$change = $about['holiday'] === null ? sprintf('el %s ya no es día feriado', $day) : sprintf('el %s es día feriado (%s)', $day, $about['holiday']);
		return sprintf('%s: %s. Ahora son %s%s', $what, $change, Spanish::quantity((float)$about['days'], $type->measure(), Unit::from((string)$about['unit'])),
			$about['returned'] === true ? ", y $whose saldo ya lo refleja." : '.');
	}

	/**
	 * A lapse warning: «Tienes días que vencen el 31 de diciembre de 2026» and the days of each
	 * Balance that lapse.
	 *
	 * @param list<array{leaveType: string, period: int, days: float, unit: string}> $lapsing
	 */
	private function lapse(INotification $notification, int $year, array $lapsing): INotification {
		$lines = [];
		$accumulable = '';
		foreach ($lapsing as $line) {
			$type = $this->rules->leaveType($line['leaveType']) ?? throw new UnknownNotificationException();
			$lines[] = sprintf('%s de %s %d', Spanish::quantity((float)$line['days'], $type->measure(), Unit::from($line['unit'])), mb_strtolower($type->title()), $line['period']);
			if ($line['leaveType'] === LegalLeaveType::AnnualLeave->value && $line['period'] === $year) {
				$accumulable = sprintf(' Para guardar tu feriado legal %d, pide acumularlo.', $year);
			}
		}
		$last = array_pop($lines);
		return $this->parsed($notification, sprintf('Tienes días que vencen el %s', Spanish::day("$year-12-31")),
			sprintf('%s: úsalos antes.%s', ucfirst($lines === [] ? $last : implode(', ', $lines) . ' y ' . $last), $accumulable), 'mis-dias');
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
