<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\Delegation;
use OCA\RecursosHumanos\Db\Movement;
use OCA\RecursosHumanos\Db\Person;
use OCA\RecursosHumanos\Db\PersonMapper;
use OCA\RecursosHumanos\Db\RegimeLineMapper;
use OCA\RecursosHumanos\Db\Request;
use OCA\RecursosHumanos\Db\RequestMapper;
use OCA\RecursosHumanos\Db\RequestStep;
use OCA\RecursosHumanos\Db\RequestStepMapper;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Ledger\Grants;
use OCA\RecursosHumanos\Ledger\LeaveType;
use OCA\RecursosHumanos\Ledger\Ledger;
use OCA\RecursosHumanos\Ledger\MovementKind;
use OCA\RecursosHumanos\People\Regime;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCA\RecursosHumanos\WorkingDays\WorkingDays;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Requests (recursos-humanos#1, Modules): a person asks for days of a Leave type, or for an
 * Accumulation, its decider approves or rejects it, and HR registers it. Withdrawal and
 * Cancellation (#8) come next.
 *
 * - **Checks at submission**, the same the preview lists while the form changes: a complete
 *   record under the Estatuto APS on those days; Annual leave only from more than a year of
 *   service; someone to decide; at least one day counted; no overlap with another Request in
 *   flight; and never above Available, year by year (stories 2, 10). A failed check refuses the
 *   send and is a line in the preview's errors, so the form keeps its count.
 * - **Available** is the Balance minus the days of the person's Requests in flight (CONTEXT.md),
 *   each day off its own year. This year's Annual leave adds the accumulated period; a later
 *   year's Balance adds what its Year close will grant.
 * - **A half day** is one day of a Leave type the Rule version allows halves for, morning or
 *   afternoon, and counts 0,5; on a weekend or a Public holiday it counts no day.
 * - **Warnings never refuse** (stories 11, 12): a split Annual leave that leaves no room for the
 *   10-day block in its year, and an Accumulation that would keep more periods than the rule
 *   allows, so the oldest lapses. The preview, and the Request while in flight, carry them.
 * - **An Accumulation** carries this year's unused Annual leave into the next year: asked once a
 *   year, decided and registered like any Request; it takes no days and writes no Movement.
 * - **Each Request cites the Rule versions it was counted with** (ADR 0002); a rejected Annual
 *   leave also cites the establishment rule that allows the rejection (ADR 0005).
 * - **Only the decider decides, and only once**; the trail records the capacity and, for a
 *   Jefatura, the Delegation, which must be on record.
 * - **Only HR registers, and only an approved Request** (ADR 0001): registering gives it the next
 *   Receipt folio and writes one use Movement per year it touches, Annual leave taking this
 *   year's days off the accumulated period first; only then does the Balance change, and the
 *   person hears of it.
 * - **HR changes the days counted for shift staff** before registering, by the establishment
 *   rule in force (ADR 0005), which the Request then cites: always with a reason, recorded in the
 *   trail beside the app's count, and never above Available.
 * - **Who reads a Request**: the person, its decider, whoever acted on it, and HR.
 *
 * @psalm-import-type RecursosHumanosAccumulationPreview from ResponseDefinitions
 * @psalm-import-type RecursosHumanosAvailable from ResponseDefinitions
 * @psalm-import-type RecursosHumanosCount from ResponseDefinitions
 * @psalm-import-type RecursosHumanosDelegation from ResponseDefinitions
 * @psalm-import-type RecursosHumanosPreview from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRequest from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRequestStep from ResponseDefinitions
 * @psalm-import-type RecursosHumanosYearCount from ResponseDefinitions
 */
class Requests {
	use TTransactional;

	/** What a person may ask for so far; the other Leave types arrive with recursos-humanos#10. */
	private const ASKED = [LeaveType::AnnualLeave, LeaveType::AdministrativeDay];
	/** A comment's or a reason's length. */
	private const TEXT_LENGTH = 1000;

	private const LEAVE_TYPE = 'Elige el tipo de permiso: feriado legal o días administrativos.';
	private const UNIT_OF_TYPE = '%s: se cuenta en %s.';
	private const LONG_COMMENT = 'El comentario va en a lo más 1000 caracteres.';
	private const NO_RECORD = 'Recursos Humanos todavía no completa tu ficha: cuando lo haga, podrás pedir días.';
	private const MISSING_DAYS = 'Recursos Humanos aún no fija tus días administrativos de %d: ingresaste a mitad de año.';
	private const HONORARIOS = 'Estás a honorarios: sin feriado legal ni días administrativos.';
	private const NOT_YET = 'Tendrás feriado legal desde el %s, al cumplir más de un año de servicio.';
	private const NOBODY = 'Nadie puede decidir tu solicitud: no tienes jefatura directa y el establecimiento no tiene Director/a en la app. Avísale a Recursos Humanos.';
	private const NO_DAYS = 'En esas fechas no hay días hábiles: son fines de semana o días feriados.';
	private const OVERLAP = 'Ya tienes una solicitud en esas fechas: %s, %s.';
	private const ABOVE = '%d: pides %s y tu disponible es %s: saldo %s%s.';
	private const ABOVE_IN_FLIGHT = ' menos %s en solicitudes en curso';
	private const NO_REQUEST = 'No encontramos esa solicitud.';
	private const NOT_DECIDER = 'Esta solicitud no la decides tú: la decide la jefatura directa de la persona o, sin jefatura, el Director/a.';
	private const DECIDED = 'Esta solicitud ya está decidida.';
	private const NO_DELEGATION = 'Recursos Humanos todavía no registra la delegación del Director/a: sin ella, la jefatura no puede decidir.';
	private const REASON = 'Escribe el motivo del rechazo: la persona lo ve en su solicitud.';
	private const LONG_REASON = 'El motivo va en a lo más 1000 caracteres.';
	private const NOT_REJECTABLE = 'El feriado legal no puede rechazarse: solo el Director/a puede moverlo dentro del año.';
	private const NOT_HR = 'Solo Recursos Humanos registra las solicitudes.';
	private const NOT_APPROVED = 'Solo se registra una solicitud aprobada.';
	private const REGISTERED = 'Esta solicitud ya está registrada.';
	private const USE = 'Folio %d: %s, %s.';
	private const NOT_ADJUSTABLE = 'Solo se ajustan los días de una solicitud aprobada.';
	private const NOT_SHIFT = 'Solo se ajustan los días del personal de turno: esta persona no lo es en su ficha.';
	private const ONE_YEAR = 'Solo se ajustan los días de una solicitud dentro de un mismo año.';
	private const NO_ADJUSTMENT = 'La norma vigente no permite ajustar los días del personal de turno.';
	private const ADJUSTMENT_REASON = 'Escribe el motivo del ajuste: queda en el recorrido de la solicitud.';
	private const ADJUSTMENT_RANGE = 'Los días van de 0,5 a %s, en días enteros o medios días.';
	private const ADJUSTMENT_ABOVE = '%d: %s son más que el disponible de la persona: %s.';
	private const HALF = 'Elige mañana o tarde para el medio día.';
	private const WHOLE_DAYS = '%s: se pide por días enteros.';
	private const ONE_HALF = 'Un medio día empieza y termina el mismo día.';
	private const BLOCK = '%d: tras esta solicitud quedan %s de feriado legal, y ninguna parte del año es de al menos %s, como pide la ley.';
	private const ACCUMULATION_ASKED = 'Ya pediste acumular tu feriado legal %d.';
	private const NOTHING_TO_ACCUMULATE = 'No te queda feriado legal %d sin usar para acumular.';
	private const THREE_PERIODS = 'Ya tienes acumulado el feriado legal %d: si acumulas el de %d, al cierre del año caduca el de %d, porque nunca se guardan más de %d períodos.';
	private const ACCUMULATION_DAYS = 'Una acumulación no cuenta días: sus días no se ajustan.';
	private const FROM_ACCUMULATED = ' Del período acumulado %d.';

	/** @var array<int, RecursosHumanosCount> each Request's count, as read so far */
	private array $counts = [];

	public function __construct(
		private RequestMapper $requests,
		private RequestStepMapper $steps,
		private PersonMapper $people,
		private RegimeLineMapper $regimes,
		private Grants $grants,
		private Ledger $ledger,
		private WorkingDays $workingDays,
		private RuleBook $rules,
		private Deciders $deciders,
		private Access $access,
		private Notices $notices,
		private Accounts $accounts,
		private IUserManager $users,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/**
	 * The count «Nueva solicitud» shows as the dates change, and the unit it counted in. With a
	 * Leave type, it counts in that type's unit, a half day as 0,5, and adds what a send would
	 * refuse on, what it warns of, and Available in each year of the range. It writes nothing.
	 *
	 * @return RecursosHumanosPreview
	 * @throws Refused malformed input: a date, the unit, the Leave type or the half day
	 */
	public function preview(string $viewer, string $from, string $to, ?string $unit, ?string $leaveType, ?string $half): array {
		if ($leaveType === null || $leaveType === '') {
			if ($half !== null && $half !== '') {
				throw new Refused(self::LEAVE_TYPE);
			}
			return $this->workingDays->count($from, $to, (string)$unit) + ['unit' => (string)$unit, 'errors' => [], 'warnings' => [], 'available' => []];
		}
		$type = self::type($leaveType);
		$typeUnit = $this->ledger->unit($type, $from);
		if ($unit !== null && $unit !== '' && $unit !== $typeUnit->value) {
			throw new Refused(sprintf(self::UNIT_OF_TYPE, $type->title(), Spanish::unit($typeUnit)));
		}
		$count = $this->counted($from, $to, $typeUnit, $this->half($type, $from, $to, $half));
		[$errors, $available, $warnings] = $this->check($viewer, $type, $typeUnit, $count, $from, $to);
		return $count + ['unit' => $typeUnit->value, 'errors' => $errors, 'warnings' => $warnings, 'available' => $available];
	}

	/**
	 * A person asks for days of a Leave type, whole or a half day: checked as the preview checks
	 * it, then pending before its decider, who hears of it.
	 *
	 * @return RecursosHumanosRequest
	 * @throws Refused malformed input, or a check refuses it
	 */
	public function ask(string $viewer, string $leaveType, string $from, string $to, string $comment, ?string $half): array {
		$type = self::type($leaveType);
		$unit = $this->ledger->unit($type, $from);
		$taken = $this->half($type, $from, $to, $half);
		$count = $this->counted($from, $to, $unit, $taken);
		$comment = self::comment($comment);

		$request = $this->atomic(function () use ($viewer, $type, $unit, $count, $from, $to, $comment, $taken): Request {
			// Two sends at the same moment are checked one after the other.
			$this->people->lock($viewer);
			[$errors] = $this->check($viewer, $type, $unit, $count, $from, $to);
			if ($errors !== []) {
				throw new Refused(implode(' ', $errors));
			}
			return $this->create($viewer, $type, RequestKind::Leave, $from, $to, $count['days'], $taken, $comment, $this->cite($type, $from, $to, $taken));
		}, $this->db);
		return $this->asked($request, $unit);
	}

	/**
	 * What asking for an Accumulation of this year's Annual leave would carry: the days left
	 * after the Requests in flight, what a send would refuse on and what it warns of. It writes
	 * nothing.
	 *
	 * @return RecursosHumanosAccumulationPreview
	 */
	public function previewAccumulation(string $viewer): array {
		return $this->accumulation($viewer);
	}

	/**
	 * A person asks to carry this year's unused Annual leave into the next year: checked as its
	 * preview checks it, then pending before its decider, who hears of it.
	 *
	 * @return RecursosHumanosRequest
	 * @throws Refused a long comment, or a check refuses it
	 */
	public function askAccumulation(string $viewer, string $comment): array {
		$comment = self::comment($comment);
		$request = $this->atomic(function () use ($viewer, $comment): Request {
			// Two sends at the same moment are checked one after the other.
			$this->people->lock($viewer);
			$accumulation = $this->accumulation($viewer);
			if ($accumulation['errors'] !== []) {
				throw new Refused(implode(' ', $accumulation['errors']));
			}
			$last = $accumulation['year'] . '-12-31';
			$rule = $this->rules->at(RuleBook::ANNUAL_LEAVE_ACCUMULATION, $last);
			return $this->create($viewer, LeaveType::AnnualLeave, RequestKind::Accumulation, $last, $last, $accumulation['days'], null, $comment,
				[['rule' => $rule->getRuleId(), 'version' => $rule->getVersion()]]);
		}, $this->db);
		return $this->asked($request, $this->ledger->unit(LeaveType::AnnualLeave, $request->getEndsOn()));
	}

	/** @return list<RecursosHumanosRequest> the viewer's own Requests, newest first */
	public function mine(string $viewer): array {
		return $this->views($this->requests->of($viewer));
	}

	/**
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 */
	public function one(string $viewer, int $id): array {
		return $this->views([$this->visible($viewer, $id)])[0];
	}

	/**
	 * «Por decidir»: the pending Requests the viewer decides, oldest first, with the Delegation in force.
	 *
	 * @return array{requests: list<RecursosHumanosRequest>, delegation: ?RecursosHumanosDelegation}
	 */
	public function toDecide(string $viewer): array {
		$deciders = [];
		$mine = [];
		foreach ($this->requests->inStates([RequestState::Pending->value]) as $request) {
			$uid = $request->getUid();
			if (!array_key_exists($uid, $deciders)) {
				$person = $this->people->byUid($uid);
				$deciders[$uid] = $person === null ? null : $this->deciders->of($person);
			}
			if ($deciders[$uid]?->includes($viewer) === true) {
				$mine[] = $request;
			}
		}
		$delegation = $this->deciders->delegation();
		return ['requests' => $this->views($mine), 'delegation' => $delegation === null ? null : $this->deciders->delegationView($delegation)];
	}

	/**
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden the viewer does not decide it
	 * @throws Refused already decided, or a Jefatura decides with no Delegation on record
	 */
	public function approve(string $viewer, int $id): array {
		return $this->decide($viewer, $id, StepKind::Approved, null);
	}

	/**
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden the viewer does not decide it
	 * @throws Refused no reason, already decided, a Jefatura decides with no Delegation on record,
	 *                 or the Rule version in force forbids rejecting Annual leave
	 */
	public function reject(string $viewer, int $id, string $reason): array {
		return $this->decide($viewer, $id, StepKind::Rejected, $reason);
	}

	/**
	 * «Por registrar»: the approved Requests, oldest first, for HR to register.
	 *
	 * @return list<RecursosHumanosRequest>
	 * @throws Forbidden the viewer is not an HR officer
	 */
	public function toRegister(string $viewer): array {
		$this->hr($viewer);
		return $this->views($this->requests->inStates([RequestState::Approved->value]));
	}

	/**
	 * HR registers an approved Request: it takes the next folio, one use Movement per year it
	 * touches takes its days off that year's Balance, this year's Annual leave off the
	 * accumulated period first, and the person hears of it. An Accumulation writes no Movement.
	 *
	 * @return RecursosHumanosRequest
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such Request
	 * @throws Refused not approved, or already registered
	 */
	public function register(string $viewer, int $id): array {
		$this->hr($viewer);
		$this->approved($id, self::NOT_APPROVED);
		$request = $this->atomic(function () use ($id, $viewer): Request {
			// The row lock makes a registration wait for an adjustment being saved and then take its
			// days; a second HR officer finds the Request Registered and is refused.
			$request = $this->requests->lock($id);
			if ($request === null || $request->getState() !== RequestState::Approved->value
				|| !$this->requests->move($id, RequestState::Approved->value, RequestState::Registered->value)) {
				throw new Refused(self::REGISTERED);
			}
			$type = LeaveType::from($request->getLeaveType());
			$request->setFolio($this->requests->nextFolio($request->getId()));
			$this->requests->update($request);
			$movements = $this->ledger->of($request->getUid());
			$thisYear = Day::year(Day::today($this->time));
			foreach ($this->takes($request) as $line) {
				$first = max($request->getStartsOn(), $line['year'] . '-01-01');
				$last = min($request->getEndsOn(), $line['year'] . '-12-31');
				$accumulated = $type === LeaveType::AnnualLeave && $line['year'] === $thisYear ? min($line['days'], $this->ledger->accumulated($movements, $thisYear)) : 0.0;
				// This year's Annual leave days come off the accumulated period first.
				foreach ([$line['year'] - 1 => $accumulated, $line['year'] => $line['days'] - $accumulated] as $period => $days) {
					if ($days <= 0) {
						continue;
					}
					$use = $this->ledger->movement($request->getUid(), $type, MovementKind::Use, $first, -$days, $this->rules->at($type->rule(), $first),
						sprintf(self::USE, (int)$request->getFolio(), $type->title(), Spanish::range($first, $last)) . ($period < $line['year'] ? sprintf(self::FROM_ACCUMULATED, $period) : ''));
					$use->setPeriodYear($period);
					$use->setActor($viewer);
					$use->setRequestId($request->getId());
					$this->ledger->write($use);
				}
			}
			$this->steps->insert($this->step($request, StepKind::Registered, $viewer, null, null, null));
			return $request;
		}, $this->db);

		$this->notices->registered($request, $this->accounts->name($viewer));
		return $this->one($viewer, $id);
	}

	/**
	 * HR changes the days counted for a shift person's approved Request before registering it,
	 * with a reason the trail keeps beside the app's count; the Request cites the establishment
	 * rule that allows it.
	 *
	 * @return RecursosHumanosRequest
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such Request
	 * @throws Refused not approved, an Accumulation, not shift staff, across two years, the rule in
	 *                 force forbids it, no reason or a long one, days out of range, or above Available
	 */
	public function adjust(string $viewer, int $id, float $days, string $reason): array {
		$this->hr($viewer);
		$this->atomic(function () use ($viewer, $id, $days, $reason): void {
			$request = $this->approved($id, self::NOT_ADJUSTABLE);
			// Asks of the person's are checked one after the other, this adjustment among them.
			$this->people->lock($request->getUid());
			$request = $this->requests->lock($id);
			if ($request === null || $request->getState() !== RequestState::Approved->value) {
				throw new Refused(self::REGISTERED);
			}
			if ($request->getKind() === RequestKind::Accumulation->value) {
				throw new Refused(self::ACCUMULATION_DAYS);
			}
			if ($this->people->byUid($request->getUid())?->getShift() !== true) {
				throw new Refused(self::NOT_SHIFT);
			}
			$years = $this->count($request)['years'];
			if (count($years) !== 1) {
				throw new Refused(self::ONE_YEAR);
			}
			$rule = $this->rules->at(RuleBook::SHIFT_STAFF_COUNT, Day::today($this->time));
			if ($rule->value()['adjustable'] !== true) {
				throw new Refused(self::NO_ADJUSTMENT);
			}
			$reason = trim($reason);
			if ($reason === '') {
				throw new Refused(self::ADJUSTMENT_REASON);
			}
			if (mb_strlen($reason) > self::TEXT_LENGTH) {
				throw new Refused(self::LONG_REASON);
			}
			$most = $this->workingDays->count($request->getStartsOn(), $request->getEndsOn(), Unit::Corridos->value)['days'];
			if ($days <= 0 || $days > $most || fmod($days * 2, 1.0) !== 0.0) {
				throw new Refused(sprintf(self::ADJUSTMENT_RANGE, Spanish::number($most)));
			}
			$type = LeaveType::from($request->getLeaveType());
			$available = $this->available($request->getUid(), $type, $years, $this->requests->of($request->getUid()), $id)[0];
			if ($days > $available['available']) {
				throw new Refused(sprintf(self::ADJUSTMENT_ABOVE, $available['year'], Spanish::days($days, $this->ledger->unit($type, $request->getStartsOn())),
					Spanish::number(max(0.0, $available['available']))));
			}

			$cited = $request->cited();
			$cite = ['rule' => $rule->getRuleId(), 'version' => $rule->getVersion()];
			if (!in_array($cite, $cited, true)) {
				$cited[] = $cite;
			}
			$request->setAdjustedDays($days);
			$request->setRuleVersions(json_encode($cited, JSON_THROW_ON_ERROR));
			$this->requests->update($request);
			$step = $this->step($request, StepKind::Adjusted, $viewer, null, null, $reason);
			$step->setDays($days);
			$this->steps->insert($step);
		}, $this->db);
		return $this->one($viewer, $id);
	}

	/** @return array<int, array<string, float>> the days of the person's Requests in flight, by year, then by Leave type */
	public function inFlight(string $uid): array {
		return $this->inFlightOf($this->requests->of($uid), null);
	}

	/** @return RecursosHumanosRequest */
	private function decide(string $viewer, int $id, StepKind $kind, ?string $reason): array {
		$request = $this->visible($viewer, $id);
		$person = $this->people->byUid($request->getUid()) ?? throw new DoesNotExistException(self::NO_REQUEST);
		$decider = $this->deciders->of($person);
		if (!$decider->includes($viewer)) {
			throw new Forbidden(self::NOT_DECIDER);
		}
		if ($request->getState() !== RequestState::Pending->value) {
			throw new Refused(self::DECIDED);
		}
		$delegation = $decider->capacity === Capacity::Delegation ? ($this->deciders->delegation() ?? throw new Refused(self::NO_DELEGATION)) : null;
		$cited = $request->cited();
		if ($kind === StepKind::Rejected) {
			$reason = trim((string)$reason);
			if ($reason === '') {
				throw new Refused(self::REASON);
			}
			if (mb_strlen($reason) > self::TEXT_LENGTH) {
				throw new Refused(self::LONG_REASON);
			}
			if ($request->getLeaveType() === LeaveType::AnnualLeave->value) {
				$rule = $this->rules->at(RuleBook::ANNUAL_LEAVE_REJECTION, Day::today($this->time));
				if ($rule->value()['rejectable'] !== true) {
					throw new Refused(self::NOT_REJECTABLE);
				}
				$cited[] = ['rule' => $rule->getRuleId(), 'version' => $rule->getVersion()];
			}
		}

		$state = $kind === StepKind::Approved ? RequestState::Approved : RequestState::Rejected;
		$this->atomic(function () use ($request, $state, $cited, $kind, $viewer, $decider, $delegation, $reason): void {
			// Another decider may have got there first.
			if (!$this->requests->move($request->getId(), RequestState::Pending->value, $state->value)) {
				throw new Refused(self::DECIDED);
			}
			if ($cited !== $request->cited()) {
				$request->setRuleVersions(json_encode($cited, JSON_THROW_ON_ERROR));
				$this->requests->update($request);
			}
			$this->steps->insert($this->step($request, $kind, $viewer, $decider->capacity, $delegation?->getId(), $reason));
		}, $this->db);

		$this->notices->decided($request, $this->accounts->name($viewer), $kind, $decider->capacity, $reason);
		return $this->one($viewer, $id);
	}

	/**
	 * What a send would refuse on, Available in each year the range touches, and what the send
	 * warns of.
	 *
	 * @param RecursosHumanosCount $count
	 * @return array{list<string>, list<RecursosHumanosAvailable>, list<string>}
	 */
	private function check(string $uid, LeaveType $type, Unit $unit, array $count, string $from, string $to): array {
		$person = $this->people->byUid($uid);
		$refusal = $this->standing($person, $type, $from, $to);
		if ($person === null || $refusal !== null) {
			return [[$refusal ?? self::NO_RECORD], [], []];
		}

		$errors = $this->nobody($person) ? [self::NOBODY] : [];
		if ($count['days'] <= 0) {
			$errors[] = self::NO_DAYS;
		}
		$theirs = $this->requests->of($uid);
		foreach ($theirs as $other) {
			if ($other->getKind() === RequestKind::Leave->value && RequestState::from($other->getState())->inFlight()
				&& $other->getStartsOn() <= $to && $other->getEndsOn() >= $from) {
				$errors[] = sprintf(self::OVERLAP, mb_strtolower(LeaveType::from($other->getLeaveType())->title()),
					Spanish::range($other->getStartsOn(), $other->getEndsOn()));
				break;
			}
		}
		$available = $this->available($uid, $type, $count['years'], $theirs, null);
		foreach ($available as $i => $year) {
			$asked = $count['years'][$i]['days'];
			if ($asked > $year['available']) {
				$errors[] = sprintf(self::ABOVE, $year['year'], Spanish::days($asked, $unit), Spanish::number(max(0.0, $year['available'])),
					Spanish::number($year['balance']), $year['inFlight'] > 0 ? sprintf(self::ABOVE_IN_FLIGHT, Spanish::number($year['inFlight'])) : '');
			}
		}
		return [$errors, $available, $this->blockWarnings($type, $count['years'], $available, $theirs, null)];
	}

	/** Why the person cannot ask for days of $type from $from to $to at all; null when they can. */
	private function standing(?Person $person, LeaveType $type, string $from, string $to): ?string {
		if ($person === null) {
			return self::NO_RECORD;
		}
		$lines = $this->regimes->of($person->getUid());
		$today = Day::today($this->time);
		if ($this->grants->missing($person, $lines, $today) !== []) {
			return sprintf(self::MISSING_DAYS, Day::year($today));
		}
		if (Regime::inForce($lines, $from) !== Regime::EstatutoAps || Regime::inForce($lines, $to) !== Regime::EstatutoAps) {
			return self::HONORARIOS;
		}
		$annualLeaveFrom = $this->grants->annualLeaveFrom($person);
		if ($type === LeaveType::AnnualLeave && $from < $annualLeaveFrom) {
			return sprintf(self::NOT_YET, Spanish::day($annualLeaveFrom));
		}
		return null;
	}

	/** Whether nobody in the app can decide the person's Requests. */
	private function nobody(Person $person): bool {
		$decider = $this->deciders->of($person);
		return $decider->capacity !== Capacity::External && $decider->uids === [];
	}

	/**
	 * The 10-day block warning (story 11) for each year where an Annual leave Request takes fewer
	 * days than the block, the year has no block registered or in flight, and what stays
	 * Available after it could not hold one.
	 *
	 * @param list<RecursosHumanosYearCount> $years the Request's days by year
	 * @param list<RecursosHumanosAvailable> $available before it, by year, as $years
	 * @param list<Request> $theirs the person's Requests
	 * @return list<string>
	 */
	private function blockWarnings(LeaveType $type, array $years, array $available, array $theirs, ?int $except): array {
		if ($type !== LeaveType::AnnualLeave) {
			return [];
		}
		$warnings = [];
		foreach ($years as $i => $line) {
			$first = $line['year'] . '-01-01';
			$block = (float)$this->rules->at(RuleBook::ANNUAL_LEAVE_BLOCK, $first)->value()['days'];
			$left = $available[$i]['available'] - $line['days'];
			if ($line['days'] < $block && $left < $block && !$this->hasBlock($theirs, $line['year'], $block, $except)) {
				$unit = $this->ledger->unit($type, $first);
				$warnings[] = sprintf(self::BLOCK, $line['year'], Spanish::days(max(0.0, $left), $unit), Spanish::days($block, $unit));
			}
		}
		return $warnings;
	}

	/**
	 * Whether one of the person's Annual leave Requests, in flight or registered, takes at least
	 * $block days of $year.
	 *
	 * @param list<Request> $theirs
	 */
	private function hasBlock(array $theirs, int $year, float $block, ?int $except): bool {
		foreach ($theirs as $request) {
			$state = RequestState::from($request->getState());
			if ($request->getId() === $except || $request->getLeaveType() !== LeaveType::AnnualLeave->value
				|| (!$state->inFlight() && $state !== RequestState::Registered)) {
				continue;
			}
			foreach ($this->takes($request) as $line) {
				if ($line['year'] === $year && $line['days'] >= $block) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * An Accumulation of this year's Annual leave, as its preview shows it and a send checks it:
	 * the days left after the Requests in flight; refused without a record that may ask Annual
	 * leave today, without a decider, with no day left, or once one is in flight or registered.
	 *
	 * @return RecursosHumanosAccumulationPreview
	 */
	private function accumulation(string $uid): array {
		$today = Day::today($this->time);
		$year = Day::year($today);
		$person = $this->people->byUid($uid);
		$refusal = $this->standing($person, LeaveType::AnnualLeave, $today, $today);
		if ($person === null || $refusal !== null) {
			return ['year' => $year, 'days' => 0.0, 'errors' => [$refusal ?? self::NO_RECORD], 'warnings' => []];
		}
		$theirs = $this->requests->of($uid);
		$movements = $this->ledger->of($uid);
		$days = 0.0;
		foreach ($this->ledger->open($movements, $year, $this->inFlightOf($theirs, null)) as $balance) {
			if ($balance['period'] === $year && $balance['leaveType'] === LeaveType::AnnualLeave->value) {
				$days = $balance['available'];
			}
		}
		$errors = $this->nobody($person) ? [self::NOBODY] : [];
		foreach ($theirs as $other) {
			$state = RequestState::from($other->getState());
			if ($other->getKind() === RequestKind::Accumulation->value && Day::year($other->getEndsOn()) === $year
				&& ($state->inFlight() || $state === RequestState::Registered)) {
				$errors[] = sprintf(self::ACCUMULATION_ASKED, $year);
				break;
			}
		}
		if ($days <= 0) {
			$errors[] = sprintf(self::NOTHING_TO_ACCUMULATE, $year);
		}
		return ['year' => $year, 'days' => max(0.0, $days), 'errors' => $errors, 'warnings' => $this->accumulationWarnings($movements, $year)];
	}

	/**
	 * The warning (story 12) that accumulating $year's Annual leave keeps more periods than the
	 * Rule version allows (the accumulated one, $year's and the next year's), so the oldest lapses.
	 *
	 * @param list<Movement> $movements the person's
	 * @return list<string>
	 */
	private function accumulationWarnings(array $movements, int $year): array {
		$periods = (int)$this->rules->at(RuleBook::ANNUAL_LEAVE_ACCUMULATION, "$year-12-31")->value()['periods'];
		$kept = ($this->ledger->accumulated($movements, $year) > 0 ? 1 : 0) + 2;
		return $kept > $periods ? [sprintf(self::THREE_PERIODS, $year - 1, $year, $year - 1, $periods)] : [];
	}

	/**
	 * Available in each of $years for days of $type: the Balance minus the days of the person's
	 * Requests in flight, $except left out. This year's Annual leave Balance includes the
	 * accumulated period; a later year's, what its Year close will grant on 1 January.
	 *
	 * @param list<RecursosHumanosYearCount> $years
	 * @param list<Request> $theirs the person's Requests
	 * @return list<RecursosHumanosAvailable>
	 */
	private function available(string $uid, LeaveType $type, array $years, array $theirs, ?int $except): array {
		$movements = $this->ledger->of($uid);
		$inFlight = $this->inFlightOf($theirs, $except);
		$thisYear = Day::year(Day::today($this->time));
		$person = $this->people->byUid($uid);
		$lines = [];
		foreach ($years as $line) {
			$year = $line['year'];
			$accumulated = $type === LeaveType::AnnualLeave && $year === $thisYear ? $this->ledger->accumulated($movements, $year) : 0.0;
			$ahead = $year > $thisYear && $person !== null ? $this->grants->ahead($person, $this->regimes->of($uid), "$year-01-01")[$type->value] ?? 0.0 : 0.0;
			$balance = $this->ledger->balance($movements, $year, $type)['balance'] + $accumulated + $ahead;
			$days = $inFlight[$year][$type->value] ?? 0.0;
			$lines[] = ['year' => $year, 'balance' => $balance, 'inFlight' => $days, 'available' => $balance - $days, 'accumulated' => $accumulated];
		}
		return $lines;
	}

	/**
	 * @param list<Request> $requests
	 * @return array<int, array<string, float>> the days in flight by year, then by Leave type
	 */
	private function inFlightOf(array $requests, ?int $except): array {
		$days = [];
		foreach ($requests as $request) {
			if ($request->getId() === $except || !RequestState::from($request->getState())->inFlight()) {
				continue;
			}
			$type = $request->getLeaveType();
			foreach ($this->takes($request) as $line) {
				$days[$line['year']][$type] = ($days[$line['year']][$type] ?? 0.0) + $line['days'];
			}
		}
		return $days;
	}

	/** @throws Forbidden the viewer is not an HR officer */
	private function hr(string $viewer): void {
		if (!$this->access->writes($viewer)) {
			throw new Forbidden(self::NOT_HR);
		}
	}

	/**
	 * @throws DoesNotExistException no such Request
	 * @throws Refused it is registered, or not approved ($refusal)
	 */
	private function approved(int $id, string $refusal): Request {
		$request = $this->requests->byId($id) ?? throw new DoesNotExistException(self::NO_REQUEST);
		return match ($request->getState()) {
			RequestState::Approved->value => $request,
			RequestState::Registered->value => throw new Refused(self::REGISTERED),
			default => throw new Refused($refusal),
		};
	}

	/**
	 * The days the Request takes off each year it touches: the app's count, or the days HR
	 * adjusted, which lie in one year; an Accumulation takes none.
	 *
	 * @return list<RecursosHumanosYearCount>
	 */
	private function takes(Request $request): array {
		if ($request->getKind() === RequestKind::Accumulation->value) {
			return [];
		}
		$adjusted = $request->getAdjustedDays();
		return $adjusted === null ? $this->count($request)['years'] : [['year' => Day::year($request->getStartsOn()), 'days' => $adjusted]];
	}

	/**
	 * @return RecursosHumanosCount the Request's range, counted in its Leave type's unit, a half
	 *                              day as 0,5; an Accumulation, its days in its year, none counted
	 */
	private function count(Request $request): array {
		if ($request->getKind() === RequestKind::Accumulation->value) {
			return ['days' => $request->getDays(), 'counted' => [], 'skipped' => [], 'years' => [['year' => Day::year($request->getEndsOn()), 'days' => $request->getDays()]]];
		}
		return $this->counts[$request->getId()] ??= $this->counted($request->getStartsOn(), $request->getEndsOn(),
			$this->ledger->unit(LeaveType::from($request->getLeaveType()), $request->getStartsOn()), Half::tryFrom((string)$request->getHalf()));
	}

	/** @return RecursosHumanosCount the range counted in $unit; a half day counts 0,5 */
	private function counted(string $from, string $to, Unit $unit, ?Half $half): array {
		$count = $this->workingDays->count($from, $to, $unit->value);
		if ($half !== null) {
			$count['days'] /= 2;
			$count['years'] = array_map(static fn (array $line): array => ['year' => $line['year'], 'days' => $line['days'] / 2], $count['years']);
		}
		return $count;
	}

	/**
	 * The half day asked for; null for whole days.
	 *
	 * @throws Refused not morning or afternoon, a Leave type taken in whole days, or more than one day
	 */
	private function half(LeaveType $type, string $from, string $to, ?string $half): ?Half {
		if ($half === null || $half === '') {
			return null;
		}
		$taken = Half::tryFrom($half) ?? throw new Refused(self::HALF);
		if (!in_array($type->value, $this->rules->at(RuleBook::HALF_DAYS, $from)->value()['leaveTypes'], true)) {
			throw new Refused(sprintf(self::WHOLE_DAYS, $type->title()));
		}
		if ($from !== $to) {
			throw new Refused(self::ONE_HALF);
		}
		return $taken;
	}

	/**
	 * @return list<array{rule: string, version: int}> the versions of the type's rules in force on
	 *                                                 the range's first and last day, with the half-day rule's for a half day
	 */
	private function cite(LeaveType $type, string $from, string $to, ?Half $half): array {
		$cited = [];
		foreach ([...$type->countedWith(), ...($half === null ? [] : [RuleBook::HALF_DAYS])] as $rule) {
			foreach ([$from, $to] as $day) {
				$version = $this->rules->at($rule, $day)->getVersion();
				$cited["$rule/$version"] = ['rule' => $rule, 'version' => $version];
			}
		}
		return array_values($cited);
	}

	/**
	 * A new pending Request with its asked step.
	 *
	 * @param list<array{rule: string, version: int}> $cited
	 */
	private function create(string $viewer, LeaveType $type, RequestKind $kind, string $from, string $to, float $days, ?Half $half, ?string $comment, array $cited): Request {
		$request = new Request();
		$request->setUid($viewer);
		$request->setLeaveType($type->value);
		$request->setKind($kind->value);
		$request->setStartsOn($from);
		$request->setEndsOn($to);
		$request->setDays($days);
		$request->setHalf($half?->value);
		$request->setState(RequestState::Pending->value);
		$request->setComment($comment);
		$request->setRuleVersions(json_encode($cited, JSON_THROW_ON_ERROR));
		$this->requests->insert($request);
		$this->steps->insert($this->step($request, StepKind::Asked, $viewer, null, null, null));
		return $request;
	}

	/**
	 * The decider hears of the Request just asked.
	 *
	 * @return RecursosHumanosRequest
	 */
	private function asked(Request $request, Unit $unit): array {
		$uid = $request->getUid();
		$person = $this->people->byUid($uid);
		if ($person !== null) {
			$this->notices->asked($request, $unit, $this->accounts->name($uid), $this->deciders->of($person));
		}
		return $this->views([$request])[0];
	}

	/**
	 * The comment trimmed; null when blank.
	 *
	 * @throws Refused over the length a comment may have
	 */
	private static function comment(string $comment): ?string {
		$comment = trim($comment);
		if (mb_strlen($comment) > self::TEXT_LENGTH) {
			throw new Refused(self::LONG_COMMENT);
		}
		return $comment === '' ? null : $comment;
	}


	/** @throws DoesNotExistException no such Request, or not the viewer's to read */
	private function visible(string $viewer, int $id): Request {
		$request = $this->requests->byId($id);
		if ($request === null || !$this->reads($viewer, $request)) {
			throw new DoesNotExistException(self::NO_REQUEST);
		}
		return $request;
	}

	private function reads(string $viewer, Request $request): bool {
		if ($request->getUid() === $viewer || $this->access->readsEveryone($viewer)) {
			return true;
		}
		$person = $this->people->byUid($request->getUid());
		if ($person !== null && $this->deciders->of($person)->includes($viewer)) {
			return true;
		}
		foreach ($this->steps->of([$request->getId()])[$request->getId()] as $step) {
			if ($step->getActor() === $viewer) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param list<Request> $requests
	 * @return list<RecursosHumanosRequest>
	 */
	private function views(array $requests): array {
		$trails = $this->steps->of(array_map(static fn (Request $request): int => $request->getId(), $requests));
		$ids = [];
		foreach ($trails as $trail) {
			foreach ($trail as $step) {
				$ids[] = $step->getDelegationId();
			}
		}
		$delegations = $this->deciders->delegations(array_values(array_unique(array_filter($ids, static fn (?int $id): bool => $id !== null))));
		$theirs = [];
		$views = [];
		foreach ($requests as $request) {
			$uid = $request->getUid();
			$theirs[$uid] ??= $this->requests->of($uid);
			$views[] = $this->view($request, $trails[$request->getId()], $delegations, $theirs[$uid]);
		}
		return $views;
	}

	/**
	 * @param list<RequestStep> $trail
	 * @param array<int, Delegation> $delegations by id
	 * @param list<Request> $theirs the person's Requests
	 * @return RecursosHumanosRequest
	 */
	private function view(Request $request, array $trail, array $delegations, array $theirs): array {
		$uid = $request->getUid();
		$type = LeaveType::from($request->getLeaveType());
		$state = RequestState::from($request->getState());
		$count = $this->count($request);
		$accumulation = $request->getKind() === RequestKind::Accumulation->value;
		$available = $state->inFlight() && !$accumulation ? $this->available($uid, $type, $count['years'], $theirs, $request->getId()) : [];
		$person = $this->people->byUid($uid);
		$user = $this->users->get($uid);
		$cited = [];
		foreach ($request->cited() as $rule) {
			$version = $this->rules->version($rule['rule'], $rule['version']);
			if ($version !== null) {
				$cited[] = RuleBook::view($version);
			}
		}
		return [
			'id' => $request->getId(),
			'person' => [
				'uid' => $uid,
				'name' => $this->accounts->name($uid),
				'rut' => (string)$person?->getRut(),
				'cargos' => $user === null ? [] : $this->access->cargosOf($user),
				'shift' => $person?->getShift() === true,
			],
			'kind' => $request->getKind(),
			'leaveType' => $type->value,
			'from' => $request->getStartsOn(),
			'to' => $request->getEndsOn(),
			'unit' => $this->ledger->unit($type, $request->getStartsOn())->value,
			'half' => $request->getHalf(),
			'days' => $request->getDays(),
			'adjustedDays' => $request->getAdjustedDays(),
			'years' => $count['years'],
			'counted' => $count['counted'],
			'skipped' => $count['skipped'],
			'state' => $state->value,
			'folio' => $request->getFolio(),
			'comment' => $request->getComment(),
			'decider' => $state === RequestState::Pending && $person !== null ? $this->deciders->view($this->deciders->of($person)) : null,
			'available' => $available,
			'warnings' => !$state->inFlight() ? [] : ($accumulation ? $this->accumulationWarnings($this->ledger->of($uid), Day::year($request->getEndsOn()))
				: $this->blockWarnings($type, $count['years'], $available, $theirs, $request->getId())),
			'ruleVersions' => $cited,
			'trail' => array_map(fn (RequestStep $step): array => $this->stepView($step, $delegations), $trail),
		];
	}

	/**
	 * @param array<int, Delegation> $delegations by id
	 * @return RecursosHumanosRequestStep
	 */
	private function stepView(RequestStep $step, array $delegations): array {
		$delegation = $delegations[$step->getDelegationId() ?? 0] ?? null;
		return [
			'kind' => $step->getKind(),
			'actor' => $this->accounts->view($step->getActor()),
			'at' => $step->getAt(),
			'capacity' => $step->getCapacity(),
			'delegation' => $delegation === null ? null : $this->deciders->delegationView($delegation),
			'note' => $step->getNote(),
			'days' => $step->getDays(),
		];
	}

	private function step(Request $request, StepKind $kind, string $actor, ?Capacity $capacity, ?int $delegation, ?string $note): RequestStep {
		$step = new RequestStep();
		$step->setRequestId($request->getId());
		$step->setKind($kind->value);
		$step->setActor($actor);
		$step->setCapacity($capacity?->value);
		$step->setDelegationId($delegation);
		$step->setAt($this->time->getTime());
		$step->setNote($note);
		return $step;
	}

	/** @throws Refused a Leave type nobody may ask for yet */
	private static function type(string $leaveType): LeaveType {
		$type = LeaveType::tryFrom($leaveType);
		if ($type === null || !in_array($type, self::ASKED, true)) {
			throw new Refused(self::LEAVE_TYPE);
		}
		return $type;
	}
}
