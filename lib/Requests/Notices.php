<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

use DateTime;
use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Db\Request;
use OCA\RecursosHumanos\Db\StandIn;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager;
use OCP\Notification\INotification;

/**
 * The Nextcloud notifications a Request sends (recursos-humanos#1, Nextcloud integration; stories
 * 18, 39): its deciders hear of the ask, the Withdraw, the asked Cancellation and an Absence
 * notice; the HR officers of a Director's ask, which they register with its outside document; the
 * person of the decision, the registration, a Cancellation not confirmed and a Registered one;
 * a Stand-in of being named; and the person of a holiday Recount, with the HR officers when it
 * wrote a Movement. Each carries what the Notifier writes in Spanish; a decision or a Withdraw
 * clears the ask from every decider's list, a decided Cancellation clears its ask, and an
 * acknowledged Absence notice clears the notice. A Reminder (#121) goes to the deciders or the HR
 * officers and leaves their lists with what it reminds of. A lapse warning (#16) tells a person which of
 * their days lapse at the Year close.
 */
class Notices {
	public const OBJECT = 'request';
	public const ASKED = 'asked';
	public const APPROVED = 'approved';
	public const REJECTED = 'rejected';
	public const REGISTERED = 'registered';
	public const WITHDRAWN = 'withdrawn';
	public const CANCELLATION_ASKED = 'cancellationAsked';
	public const CANCELLATION_NOT_CONFIRMED = 'cancellationNotConfirmed';
	public const CANCELLED = 'cancelled';
	public const INFORMED = 'informed';
	public const EXTERNAL = 'external';
	public const RECOUNTED = 'recounted';
	public const RECOUNTED_FOR_HR = 'recountedForHr';
	/** The Reminder of a Request waiting for a decision, to its deciders. */
	public const REMIND_DECIDE = 'remindDecide';
	/** The Reminder of a Request waiting to be Registered, to the HR officers. */
	public const REMIND_REGISTER = 'remindRegister';
	/** A Stand-in's naming, about the Stand-in rather than a Request. */
	public const STAND_IN = 'standIn';
	/** A lapse warning, about the day it went out rather than a Request. */
	public const LAPSE = 'lapse';
	/** A Recount offer, about the Recount offer rather than a Request. */
	public const RECOUNT_OFFER = 'recountOffer';

	public function __construct(
		private IManager $notifications,
		private ITimeFactory $time,
	) {
	}

	/** Each of the deciders hears that $name asks, and for how many days or hours. */
	public function asked(Request $request, Unit $unit, string $name, Decider $decider): void {
		foreach ($decider->uids as $uid) {
			$this->notifications->notify($this->notification($request, $uid, self::ASKED, ['name' => $name, 'unit' => $unit->value]));
		}
	}

	/**
	 * Each HR officer hears that the Director, $name, asks, to register it with the outside document.
	 *
	 * @param list<string> $officers
	 */
	public function askedOutside(Request $request, Unit $unit, string $name, array $officers): void {
		foreach ($officers as $uid) {
			$this->notifications->notify($this->notification($request, $uid, self::EXTERNAL, ['name' => $name, 'unit' => $unit->value]));
		}
	}

	/**
	 * Each of $to is reminded that the Request of $name has waited since $since.
	 *
	 * @param string $subject REMIND_DECIDE or REMIND_REGISTER
	 * @param list<string> $to
	 */
	public function remind(Request $request, string $subject, array $to, string $name, string $since): void {
		foreach ($to as $uid) {
			$this->notifications->notify($this->notification($request, $uid, $subject, ['name' => $name, 'since' => $since]));
		}
	}

	/** The Stand-in hears that they stand in for the Jefatura, $jefatura, and for which days. */
	public function named(StandIn $standIn, string $jefatura): void {
		$this->notifications->notify($this->notifications->createNotification()
			->setApp(Application::APP_ID)
			->setUser($standIn->getStandIn())
			->setDateTime(new DateTime('@' . $this->time->getTime()))
			->setObject(self::STAND_IN, (string)$standIn->getId())
			->setSubject(self::STAND_IN, ['jefatura' => $jefatura, 'from' => $standIn->getStartsOn(), 'to' => $standIn->getEndsOn()]));
	}

	/**
	 * The person hears, by the lapse warning of $day, which of their days lapse at the close of
	 * $year unless used (story 5).
	 *
	 * @param list<array{leaveType: string, period: int, days: float, unit: string}> $lapsing
	 */
	public function lapses(string $uid, string $day, int $year, array $lapsing): void {
		$this->notifications->notify($this->notifications->createNotification()
			->setApp(Application::APP_ID)
			->setUser($uid)
			->setDateTime(new DateTime('@' . $this->time->getTime()))
			->setObject(self::LAPSE, $day)
			->setSubject(self::LAPSE, ['year' => $year, 'lapsing' => $lapsing]));
	}

	/**
	 * Every HR officer hears that a Recount offer opened from $from.
	 *
	 * @param list<string> $officers
	 */
	public function recountOffered(int $offer, string $from, array $officers): void {
		foreach ($officers as $uid) {
			$this->notifications->notify($this->notifications->createNotification()
				->setApp(Application::APP_ID)
				->setUser($uid)
				->setDateTime(new DateTime('@' . $this->time->getTime()))
				->setObject(self::RECOUNT_OFFER, (string)$offer)
				->setSubject(self::RECOUNT_OFFER, ['from' => $from]));
		}
	}

	/** Each of the deciders hears that $name informs an absence. */
	public function informed(Request $request, string $name, Decider $decider): void {
		foreach ($decider->uids as $uid) {
			$this->notifications->notify($this->notification($request, $uid, self::INFORMED, ['name' => $name]));
		}
	}

	/** The Absence notice leaves every decider's list. */
	public function acknowledged(Request $request): void {
		$this->processed($request, self::INFORMED);
	}

	/** The ask leaves every decider's list, and the person hears the decision. */
	public function decided(Request $request, string $name, StepKind $kind, Capacity $capacity, ?string $standsInFor, ?string $reason): void {
		$this->processed($request, self::ASKED);
		$this->processed($request, self::REMIND_DECIDE);
		$this->notifications->notify($this->notification($request, $request->getUid(), $kind === StepKind::Approved ? self::APPROVED : self::REJECTED,
			['name' => $name, 'capacity' => $capacity->value, 'standsInFor' => $standsInFor, 'reason' => $reason]));
	}

	/** The person hears that HR registered the Request, and its folio. */
	public function registered(Request $request, string $name): void {
		$this->processed($request, self::REMIND_REGISTER);
		$this->notifications->notify($this->notification($request, $request->getUid(), self::REGISTERED, ['name' => $name, 'folio' => (string)$request->getFolio()]));
	}

	/** The ask leaves every decider's list, and each of them hears that $name withdrew it. */
	public function withdrawn(Request $request, string $name, Decider $decider): void {
		$this->processed($request, self::ASKED);
		$this->processed($request, self::REMIND_DECIDE);
		$this->processed($request, self::REMIND_REGISTER);
		foreach ($decider->uids as $uid) {
			$this->notifications->notify($this->notification($request, $uid, self::WITHDRAWN, ['name' => $name]));
		}
	}

	/** Each of the deciders hears that $name asks for the Cancellation. */
	public function cancellationAsked(Request $request, string $name, Decider $decider): void {
		foreach ($decider->uids as $uid) {
			$this->notifications->notify($this->notification($request, $uid, self::CANCELLATION_ASKED, ['name' => $name]));
		}
	}

	/** The asked Cancellation leaves every decider's list; the person hears when it is not confirmed, and why. */
	public function cancellationDecided(Request $request, string $name, StepKind $kind, ?string $reason): void {
		$this->processed($request, self::CANCELLATION_ASKED);
		if ($kind === StepKind::CancellationNotConfirmed) {
			$this->notifications->notify($this->notification($request, $request->getUid(), self::CANCELLATION_NOT_CONFIRMED, ['name' => $name, 'reason' => $reason]));
		}
	}

	/** The person hears that HR registered the Cancellation. */
	public function cancelled(Request $request, string $name): void {
		$this->processed($request, self::REMIND_REGISTER);
		$this->notifications->notify($this->notification($request, $request->getUid(), self::CANCELLED, ['name' => $name]));
	}

	/**
	 * The person, $name, hears that a change to the Public holiday list on $day recounted the
	 * Request, and so does each HR officer in $officers.
	 *
	 * @param string|null $holiday the new holiday's name; null when the day stopped being one
	 * @param bool $returned whether the Recount wrote a Movement
	 * @param list<string> $officers
	 */
	public function recounted(Request $request, string $name, string $day, ?string $holiday, Unit $unit, bool $returned, array $officers): void {
		$about = ['name' => $name, 'day' => $day, 'holiday' => $holiday, 'unit' => $unit->value, 'returned' => $returned];
		$this->notifications->notify($this->notification($request, $request->getUid(), self::RECOUNTED, $about));
		foreach ($officers as $uid) {
			$this->notifications->notify($this->notification($request, $uid, self::RECOUNTED_FOR_HR, $about));
		}
	}

	/** Everyone's notifications of $subject about the Request leave their lists. */
	private function processed(Request $request, string $subject): void {
		$notification = $this->notifications->createNotification();
		$notification->setApp(Application::APP_ID)->setObject(self::OBJECT, (string)$request->getId())->setSubject($subject);
		$this->notifications->markProcessed($notification);
	}

	/** @param array<string, string|bool|null> $about */
	private function notification(Request $request, string $to, string $subject, array $about): INotification {
		return $this->notifications->createNotification()
			->setApp(Application::APP_ID)
			->setUser($to)
			->setDateTime(new DateTime('@' . $this->time->getTime()))
			->setObject(self::OBJECT, (string)$request->getId())
			->setSubject($subject, $about + [
				'kind' => $request->getKind(),
				'leaveType' => $request->getLeaveType(),
				'from' => $request->getStartsOn(),
				'to' => $request->getEndsOn(),
				'days' => $request->getDays(),
			]);
	}
}
