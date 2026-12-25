<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Requests;

use APS\Common\Text;
use DateTimeImmutable;
use LogicException;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Accounts;
use OCA\RecursosHumanos\Audit;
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
use OCA\RecursosHumanos\Events\Events;
use OCA\RecursosHumanos\Events\RequestAcknowledged;
use OCA\RecursosHumanos\Events\RequestCancellationAsked;
use OCA\RecursosHumanos\Events\RequestCancellationConfirmed;
use OCA\RecursosHumanos\Events\RequestCancellationNotConfirmed;
use OCA\RecursosHumanos\Events\RequestCancellationRegistered;
use OCA\RecursosHumanos\Events\RequestDecided;
use OCA\RecursosHumanos\Events\RequestRecounted;
use OCA\RecursosHumanos\Events\RequestRegistered;
use OCA\RecursosHumanos\Events\RequestSubmitted;
use OCA\RecursosHumanos\Events\RequestWithdrawn;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Ledger\Absence;
use OCA\RecursosHumanos\Ledger\Grants;
use OCA\RecursosHumanos\Ledger\LeaveType;
use OCA\RecursosHumanos\Ledger\Ledger;
use OCA\RecursosHumanos\Ledger\LegalLeaveType;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\Ledger\MovementKind;
use OCA\RecursosHumanos\Ledger\Relationship;
use OCA\RecursosHumanos\People\Regime;
use OCA\RecursosHumanos\Reason;
use OCA\RecursosHumanos\Receipts\Receipts;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCA\RecursosHumanos\WorkingDays\WorkingDays;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\FilesystemTornDownEvent;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Requests (recursos-humanos#1, Modules): a person asks for days of a Leave type, or for an
 * Accumulation, its decider approves or rejects it, and HR registers it; the person may Withdraw
 * it or ask for its Cancellation.
 *
 * - **Checks at submission**, the same the preview lists while the form changes: a complete
 *   record under the Estatuto APS on those days; Annual leave only from more than a year of
 *   service; someone to decide; at least one day counted; no overlap with another Request in
 *   flight; never above Available, year by year (stories 2, 10); and unpaid leave never above its
 *   rule's days in a year, counting the person's unpaid leave in flight or Registered. A failed
 *   check refuses the send and is a line in the preview's errors, so the form keeps its count.
 * - **Warnings never refuse** (stories 11, 13): marriage or civil union asked fewer days ahead
 *   than its rule's notice, and a split Annual leave that leaves no room for the 10-day block in
 *   its year, are lines in the preview's warnings; the Request carries the 10-day one while in
 *   flight.
 * - **A fixed-length Leave type** (marriage or civil union, bereavement, birth) lasts the days its
 *   Rule version gives, a bereavement's by the relationship: the app finds the last day from the
 *   first (story 13), and refuses another.
 * - **On someone's behalf** (story 36): an HR officer, for anyone with a record, or the person's
 *   Jefatura enters the Request by the person's account; it is the person's, checked against their
 *   days and decided as theirs, and it keeps who entered it, who is also the trail's first actor.
 * - **An hour-based Leave type** (#11) takes the hours asked on one day, which must be one its
 *   unit counts; its count, Available and Movements are in hours.
 * - **A Leave type that needs no approval** (#11) goes straight to «Por registrar», approved,
 *   with no decider and nobody to tell.
 * - **«Ingresada después»** (story 14): a Request whose first day has passed is allowed, for
 *   everyone, and keeps the mark.
 * - **Available** is the Balance minus the days of the person's Requests in flight (CONTEXT.md),
 *   each day off its own year; a year's Balance adds the earlier periods still open in it (what
 *   a Year close carried over, or an Initial load set), and a later year's adds what its Year
 *   close will grant. Registering takes a year's days off those earlier periods first (#16).
 * - **A half day** is one day of a Leave type the Rule version allows halves for, morning or
 *   afternoon, and counts 0,5; on a weekend or a Public holiday it counts no day.
 * - **An Accumulation** carries this year's unused Annual leave into the next year: asked once a
 *   year, decided and registered like any Request; it takes no days and writes no Movement. While
 *   an earlier period it would keep beyond the Accumulation rule's periods is open, its preview
 *   and the Request in flight warn that that period lapses (#16).
 * - **Each Request cites the Rule versions it was counted with** (ADR 0002); a rejected Annual
 *   leave also cites the establishment rule that allows the rejection (ADR 0005), and an approval
 *   or a rejection the Stand-in chain moved cites that establishment rule.
 * - **Only the decider decides, and only once**; the trail records the capacity and, for a
 *   Jefatura or a Stand-in, the Delegation, which must be on record, and the Jefatura a Stand-in
 *   decided for. An approval never goes above Available in a year the Request touches, which a
 *   correction of the Balance after the ask can bring about (#18).
 * - **Only HR registers, and only an approved Request or the Director's pending one** (ADR 0001),
 *   which takes the outside document's number and date and whose ask HR hears of: registering
 *   gives it the next Receipt folio, writes one use Movement per year it touches and files its
 *   Receipt (Receipts, #21); only then does the Balance change, and the person hears of it.
 * - **HR changes the days counted for shift staff** before registering, by the establishment
 *   rule in force (ADR 0005), which the Request then cites: always with a reason, recorded in the
 *   trail beside the app's count, and never above Available.
 * - **Only the person Withdraws, and only before a decision** (#8): no Movement, so Available
 *   frees its days, and the deciders hear of it.
 * - **A Cancellation** (#8): only the person asks for it, of an approved or Registered Request
 *   whose first day is still ahead; from that day, only HR corrects. Its decider confirms it, or
 *   does not confirm it with a reason the person reads, which leaves the Request as it was. HR
 *   registers a confirmed one: the Request is Cancelled, and a Registered Request gets back the
 *   days of each of its use Movements by a cancellation Movement.
 * - **An Absence notice** (#12, stories 26, 37): a person on honorarios, who asks for no other
 *   Leave type, informs it to their decider, who acknowledges it; it keeps no Balance and nobody
 *   decides it.
 * - **A Sick leave** (#12, story 53): only HR records it, by its dates alone, Registered at once
 *   with no Movement; over a Registered Annual leave it gives no day back, which its trail says
 *   by the establishment rule it cites (ADR 0005). Only HR corrects it.
 * - **Who reads a Request**: the person, their Jefatura, its decider, whoever acted on it, HR and
 *   the Overview groups; a Sick leave reads «Ausente», with its dates alone, to everyone but its
 *   person and HR.
 * - **Away** (#14, stories 29, 34): a person is away on the days of an approved or Registered
 *   Request, but an Accumulation, which takes no day, or an informed or acknowledged Absence
 *   notice. «Mi equipo» lists each teammate's next absences, those whose last day is today or
 *   later, and a card in «Por decidir» lists the people who share its person's Jefatura and are
 *   away on overlapping dates.
 * - **Totals** (#15, stories 70, 75): HR and the Overview groups read the days of each Leave type
 *   in the current month or year, by each Request's dates.
 * - **The holiday Recount** (#17, stories 18, 64): a change to the Public holiday list counts
 *   again, at once, each Request that covers the day; its days follow, and a Registered one
 *   gets the difference back, or taken again, by a holiday return Movement in the periods its
 *   registration took the days from.
 *
 * @psalm-import-type RecursosHumanosAccumulationPreview from ResponseDefinitions
 * @psalm-import-type RecursosHumanosAvailable from ResponseDefinitions
 * @psalm-import-type RecursosHumanosCount from ResponseDefinitions
 * @psalm-import-type RecursosHumanosDelegation from ResponseDefinitions
 * @psalm-import-type RecursosHumanosLeaveType from ResponseDefinitions
 * @psalm-import-type RecursosHumanosPreview from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRequest from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRequestLine from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRequestStep from ResponseDefinitions
 * @psalm-import-type RecursosHumanosTotal from ResponseDefinitions
 * @psalm-import-type RecursosHumanosYearCount from ResponseDefinitions
 */
class Requests {
	use TTransactional;

	/** A comment's or a reason's length. */
	private const TEXT_LENGTH = 1000;

	private const LEAVE_TYPE = 'Elige el tipo de permiso.';
	private const RELATIONSHIP = 'Elige el parentesco con la persona fallecida.';
	private const NOT_BEREAVEMENT = 'Solo el permiso por fallecimiento lleva parentesco.';
	private const FIXED_END = '%s: son %s desde el %s, hasta el %s.';
	private const NO_ENTRANT = 'No encontramos a esa persona entre las que puedes ingresar solicitudes: Recursos Humanos ingresa por cualquiera, y cada jefatura, por las personas a su cargo.';
	private const UNPAID_ABOVE = '%d: con esta solicitud sumas %s sin goce de remuneraciones, y el máximo del año es %s.';
	private const NOTICE = '%s: la ley pide avisar con %d días de anticipación, y esta solicitud empieza el %s.';
	private const UNIT_OF_TYPE = '%s: se cuenta en %s.';
	private const NOT_HOURS = 'Solo un permiso en horas lleva horas.';
	private const HOURS = 'Las horas van de 0,5 a 24, en horas enteras o medias horas.';
	private const ONE_DAY = 'Un permiso en horas es de un solo día: «Hasta» es el mismo día que «Desde».';
	private const LONG_COMMENT = 'El comentario va en a lo más 1000 caracteres.';
	/** The written signature's columns' length. */
	private const SIGNATURE_LENGTH = 200;
	private const UNSIGNED = 'Escribe los nombres y los apellidos.';
	private const LONG_SIGNATURE = 'Los nombres y los apellidos van en a lo más 200 caracteres cada uno.';
	private const NO_RECORD = 'Tu ficha todavía no está lista: vuelve a intentarlo en una hora.';
	private const MISSING_DAYS = 'Recursos Humanos aún no fija tus días administrativos de %d: ingresaste a mitad de año.';
	private const HONORARIOS = 'Estás a honorarios: sin feriado legal ni días administrativos. Para ausentarte, envía un aviso de ausencia a tu jefatura.';
	private const NOT_HONORARIOS = 'El aviso de ausencia es para quienes están a honorarios: pide el tipo de permiso que corresponde.';
	private const NOT_INFORMED = 'Solo se toma conocimiento de un aviso de ausencia informado.';
	private const SICK_LEAVE_BY_HR = 'La licencia médica la registra Recursos Humanos, solo con sus fechas.';
	private const NOT_HR_SICK_LEAVE = 'Solo Recursos Humanos registra las licencias médicas.';
	private const SICK_LEAVE_CANCELLATION = 'La licencia médica la corrige Recursos Humanos.';
	private const OVER_ANNUAL_LEAVE = 'No devuelve días del feriado legal registrado (%s): regla del establecimiento «%s».';
	private const FOLIO_RANGE = 'folio %d, %s';
	/** A Sick leave's Leave type to everyone but its person and HR, outside systems among them (Events). */
	public const ABSENT = 'absent';
	private const NOT_YET = 'Tendrás feriado legal desde el %s, al cumplir más de un año de servicio.';
	private const NOBODY = 'Nadie puede decidir tu solicitud: no tienes jefatura directa y el establecimiento no tiene Director/a en la app. Avísale a Recursos Humanos.';
	private const NO_DAYS = 'En esas fechas no hay días hábiles: son fines de semana o días feriados.';
	private const OVERLAP = 'Ya tienes una solicitud en esas fechas: %s, %s.';
	private const ABOVE = '%d: pides %s y tu disponible es %s: saldo %s%s.';
	private const ABOVE_IN_FLIGHT = ' menos %s en solicitudes en curso';
	private const NO_REQUEST = 'No encontramos esa solicitud.';
	private const NOT_DECIDER = 'Esta solicitud no la decides tú: la decide la jefatura directa de la persona o quien la subroga; sin jefatura o mientras Recursos Humanos no registre la delegación, el Director/a o, si falta, el Subdirector/a.';
	private const DECIDED = 'Esta solicitud ya está decidida.';
	private const ABOVE_AVAILABLE = 'Pide más de lo disponible en %d.';
	private const REASON = 'Escribe el motivo del rechazo: la persona lo ve en su solicitud.';
	private const NOT_REJECTABLE = 'El feriado legal no puede rechazarse: solo el Director/a puede moverlo dentro del año.';
	private const NOT_HR = 'Solo Recursos Humanos registra las solicitudes.';
	private const NOT_APPROVED = 'Solo se registra una solicitud aprobada.';
	private const REGISTERED = 'Esta solicitud ya está registrada.';
	private const NOT_OUTSIDE = 'Solo la solicitud del Director/a por registrar lleva documento externo.';
	private const OUTSIDE = 'La solicitud del Director/a se decide fuera de la app: regístrala con el número y la fecha del documento externo.';
	private const USE = 'Folio %d: %s, %s.';
	private const NOT_ADJUSTABLE = 'Solo se ajustan los días de una solicitud aprobada.';
	private const NOT_SHIFT = 'Solo se ajustan los días del personal de turno: esta persona no lo es en su ficha.';
	private const ONE_YEAR = 'Solo se ajustan los días de una solicitud dentro de un mismo año.';
	private const NO_ADJUSTMENT = 'La norma vigente no permite ajustar los días del personal de turno.';
	private const ADJUSTMENT_REASON = 'Escribe el motivo del ajuste: queda en el recorrido de la solicitud.';
	private const ADJUSTMENT_RANGE = 'Los días van de 0,5 a %s, en días enteros o medios días.';
	private const ADJUSTMENT_ABOVE = '%d: %s son más que el disponible de la persona: %s.';
	private const NOT_THEIRS = 'Solo la persona de la solicitud desiste de ella o pide su anulación.';
	private const NOT_PENDING = 'Solo se desiste de una solicitud que nadie ha decidido; si ya está aprobada, pide su anulación.';
	private const NOT_CANCELLABLE = 'Solo se pide la anulación de una solicitud aprobada; si nadie la ha decidido, desiste de ella.';
	private const CANCELLATION_ASKED = 'La anulación de esta solicitud ya está pedida.';
	private const STARTED = 'Esta solicitud ya empezó: desde su primer día, solo Recursos Humanos la corrige.';
	private const NO_CANCELLATION = 'No hay una anulación pedida por decidir en esta solicitud.';
	private const CANCELLATION_REASON = 'Escribe el motivo: la persona lo ve en su solicitud.';
	private const NOT_CONFIRMED = 'Solo se registra una anulación confirmada por quien decide la solicitud.';
	private const CANCELLED = 'Esta anulación ya está registrada.';
	private const CANCELLATION_CONFIRMED = 'Esta solicitud tiene una anulación confirmada: registra la anulación.';
	private const CANCELLATION = 'Anulación del folio %d: %s, %s.';
	private const HOLIDAY_RETURN = 'Devolución por nuevo día feriado: folio %d, %s, %s.';
	private const HOLIDAY_TAKEN = 'Día feriado quitado: folio %d, %s, %s.';
	private const NOT_READER = 'Solo Recursos Humanos y los grupos con vista general ven los totales.';
	private const PERIOD = 'Elige el periodo: el mes o el año en curso.';
	private const HALF = 'Elige mañana o tarde para el medio día.';
	private const WHOLE_DAYS = '%s: se pide por días enteros.';
	private const ONE_HALF = 'Un medio día empieza y termina el mismo día.';
	private const BLOCK = '%d: tras esta solicitud quedan %s de feriado legal, y ninguna parte del año es de al menos %s, como pide la ley.';
	private const ACCUMULATION_ASKED = 'Ya pediste acumular tu feriado legal %d.';
	private const NOTHING_TO_ACCUMULATE = 'No te queda feriado legal %d sin usar para acumular.';
	private const ACCUMULATION_DAYS = 'Una acumulación no cuenta días: sus días no se ajustan.';
	private const OLDEST_LAPSES = 'Tu feriado legal %d vence el %s: no se guardan más de %d períodos.';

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
		private Receipts $receipts,
		private Accounts $accounts,
		private IUserManager $users,
		private ITimeFactory $time,
		private IDBConnection $db,
		private Events $events,
		private Audit $audit,
		IEventDispatcher $dispatcher,
	) {
		// A worker's next background job counts each Request again (RuleBook::__construct).
		$dispatcher->addListener(FilesystemTornDownEvent::class, function (): void {
			$this->counts = [];
		});
	}

	/**
	 * The count «Nueva solicitud» shows as the dates change, and the unit it counted in. With a
	 * Leave type, it counts in that type's unit, from its first day to the last a fixed-length
	 * type reaches, a half day as 0,5, and adds, for the viewer or the person $uid they enter it
	 * for, what a send would refuse on, its warnings and Available in each year of the range. It
	 * writes nothing.
	 *
	 * @return RecursosHumanosPreview
	 * @throws Refused malformed input: a date, the unit, the Leave type, the relationship or the half day
	 * @throws DoesNotExistException $for is nobody the viewer may enter a Request for
	 */
	public function preview(string $viewer, string $from, string $to, ?string $unit, ?string $leaveType, ?string $relationship, ?string $for, ?float $hours, ?string $half): array {
		if ($leaveType === null || $leaveType === '') {
			if ($half !== null && $half !== '') {
				throw new Refused(self::LEAVE_TYPE);
			}
			return $this->workingDays->count($from, $to, (string)$unit) + ['to' => $to, 'unit' => (string)$unit, 'errors' => [], 'warnings' => [], 'available' => []];
		}
		$type = $this->type($leaveType);
		$kin = self::relationship($type, $relationship);
		$typeUnit = $this->ledger->unit($type, $from, $kin);
		if ($unit !== null && $unit !== '' && $unit !== $typeUnit->value) {
			throw new Refused(sprintf(self::UNIT_OF_TYPE, $type->title(), Spanish::unit($typeUnit)));
		}
		$hours = self::hours($type, $hours);
		$to = $this->lastDay($type, $kin, $from, $to);
		$count = $this->countOf($from, $to, $typeUnit, $hours, $this->half($type, $from, $to, $half));
		[$errors, $available, $warnings] = $this->check($this->entrant($viewer, $for), $type, $typeUnit, $count, $from, $to);
		return $count + ['to' => $to, 'unit' => $typeUnit->value, 'errors' => $errors, 'warnings' => $warnings, 'available' => $available];
	}

	/**
	 * «Nueva solicitud»'s type picker: each Leave type with its unit, its measure, whether it
	 * needs approval and, when its rule sets them, its days, by the Rule versions in force today;
	 * a bereavement's, per relationship. The Absence notice comes last.
	 *
	 * @return list<RecursosHumanosLeaveType>
	 */
	public function leaveTypes(): array {
		$today = Day::today($this->time);
		return array_map(fn (LeaveType $type): array => ['id' => $type->id(), 'title' => $type->title(), 'balance' => $type->keepsBalance()]
			+ ($type === LegalLeaveType::Bereavement ? ['unit' => null, 'days' => null] : $this->length($type, $today, null))
			+ ['relationships' => $type !== LegalLeaveType::Bereavement ? [] : array_map(
				fn (Relationship $kin): array => ['id' => $kin->value, 'title' => $kin->title()] + $this->length($type, $today, $kin), Relationship::cases())]
			+ ['measure' => $type->measure()->value, 'needsApproval' => $type->needsApproval()],
			$this->offered());
	}

	/**
	 * «En nombre de»: the people the viewer may enter a Request for, by name.
	 *
	 * @return list<array{uid: string, name: string}>
	 */
	public function onBehalf(string $viewer): array {
		$people = [];
		foreach ($this->people->all() as $person) {
			if ($person->getUid() !== $viewer && $this->entersFor($viewer, $person)) {
				$people[] = ['uid' => $person->getUid(), 'name' => $this->accounts->name($person->getUid())];
			}
		}
		usort($people, static fn (array $a, array $b): int => strcmp(Text::fold($a['name']), Text::fold($b['name'])));
		return $people;
	}

	/**
	 * A person asks for days or hours of a Leave type, whole or a half day, or an HR officer or their Jefatura enters
	 * it for them by their account: checked as the preview checks it, then pending before its decider,
	 * who hears of it; a type that needs no approval goes straight to «Por registrar», approved,
	 * and an Absence notice waits, informed, for its decider to acknowledge it.
	 *
	 * @return RecursosHumanosRequest
	 * @throws Refused malformed input, or a check refuses it
	 * @throws DoesNotExistException $for is nobody the viewer may enter a Request for
	 */
	public function ask(string $viewer, string $leaveType, string $from, string $to, string $givenNames, string $surnames, string $comment, ?string $relationship, ?string $for, ?float $hours, ?string $half): array {
		$type = $this->type($leaveType);
		$kin = self::relationship($type, $relationship);
		$unit = $this->ledger->unit($type, $from, $kin);
		$hours = self::hours($type, $hours);
		$to = $this->lastDay($type, $kin, $from, $to);
		$taken = $this->half($type, $from, $to, $half);
		$count = $this->countOf($from, $to, $unit, $hours, $taken);
		$comment = self::comment($comment);
		$signature = self::writtenSignature($givenNames, $surnames);
		$uid = $this->entrant($viewer, $for);

		$request = $this->atomic(function () use ($viewer, $uid, $type, $kin, $unit, $count, $from, $to, $comment, $taken, $signature): Request {
			// Two sends at the same moment are checked one after the other.
			$person = $this->people->lock($uid);
			// Whether the viewer may enter a Request for the person is checked again under the lock.
			if ($uid !== $viewer && ($person === null || !$this->entersFor($viewer, $person))) {
				throw new DoesNotExistException(self::NO_ENTRANT);
			}
			[$errors] = $this->check($uid, $type, $unit, $count, $from, $to);
			if ($errors !== []) {
				throw new Refused(implode(' ', $errors));
			}
			return $this->create($viewer, $uid, $type, RequestKind::Leave, $from, $to, $count['days'], $taken, $kin, $comment, $this->cite($type, $from, $to, $taken), $signature);
		}, $this->db);
		return $this->asked($viewer, $request, $unit);
	}

	/**
	 * What asking for an Accumulation of this year's Annual leave would carry: the days left
	 * after the Requests in flight, in the unit they count in, and what a send would refuse on. It
	 * writes nothing.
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
	public function askAccumulation(string $viewer, string $givenNames, string $surnames, string $comment): array {
		$comment = self::comment($comment);
		$signature = self::writtenSignature($givenNames, $surnames);
		$request = $this->atomic(function () use ($viewer, $comment, $signature): Request {
			// Two sends at the same moment are checked one after the other.
			$this->people->lock($viewer);
			$accumulation = $this->accumulation($viewer);
			if ($accumulation['errors'] !== []) {
				throw new Refused(implode(' ', $accumulation['errors']));
			}
			$last = $accumulation['year'] . '-12-31';
			$rule = $this->rules->at(RuleBook::ANNUAL_LEAVE_ACCUMULATION, $last);
			return $this->create($viewer, $viewer, LegalLeaveType::AnnualLeave, RequestKind::Accumulation, $last, $last, $accumulation['days'], null, null, $comment,
				[['rule' => $rule->getRuleId(), 'version' => $rule->getVersion()]], $signature);
		}, $this->db);
		return $this->asked($viewer, $request, $this->ledger->unit(LegalLeaveType::AnnualLeave, $request->getEndsOn()));
	}

	/** @return list<RecursosHumanosRequest> the viewer's own Requests, newest first */
	public function mine(string $viewer): array {
		return $this->views($viewer, $this->requests->of($viewer));
	}

	/**
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 */
	public function one(string $viewer, int $id): array {
		return $this->views($viewer, [$this->visible($viewer, $id)])[0];
	}

	/**
	 * The Receipt of a Registered Request (#21), for whoever reads the Request, and its file name.
	 *
	 * @return array{string, string}
	 * @throws DoesNotExistException no such Request, not the viewer's to read, or it has no Receipt
	 */
	public function receipt(string $viewer, int $id): array {
		$request = $this->visible($viewer, $id);
		return $this->receipts->read($id, (int)$request->getFolio());
	}

	/**
	 * «Por decidir»: the pending Requests, the Absence notices to acknowledge and the asked
	 * Cancellations the viewer decides, oldest first, with the Delegation in force and, for each
	 * card, the teammates away on overlapping dates, soonest first.
	 *
	 * @return array{requests: list<RecursosHumanosRequest>, delegation: ?RecursosHumanosDelegation, away: list<array{request: int, absence: RecursosHumanosRequestLine}>}
	 */
	public function toDecide(string $viewer): array {
		$deciders = [];
		$mine = [];
		$queue = self::oldestFirst($this->requests->inStates([RequestState::Pending->value, RequestState::Informed->value]),
			$this->requests->inStates([RequestState::Approved->value, RequestState::Registered->value], CancellationState::Asked->value));
		foreach ($queue as $request) {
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
		return ['requests' => $this->views($viewer, $mine), 'delegation' => $delegation === null ? null : $this->deciders->delegationView($delegation),
			'away' => $this->awayDuring($viewer, $mine)];
	}

	/**
	 * «Mi equipo»'s Requests of a person: those waiting for a decision, oldest first, and the next
	 * absences, whose last day is today or later, soonest first.
	 *
	 * @return array{pending: list<RecursosHumanosRequestLine>, absences: list<RecursosHumanosRequestLine>}
	 */
	public function ofTeamMember(string $viewer, string $uid): array {
		$today = Day::today($this->time);
		$theirs = array_reverse($this->requests->of($uid));
		$pending = array_filter($theirs, static fn (Request $request): bool => $request->getState() === RequestState::Pending->value);
		$absences = array_filter($theirs, static fn (Request $request): bool => self::away($request) && $request->getEndsOn() >= $today);
		return [
			'pending' => array_values(array_map(fn (Request $request): array => $this->line($viewer, $request), $pending)),
			'absences' => array_map(fn (Request $request): array => $this->line($viewer, $request), self::soonestFirst($absences)),
		];
	}

	/**
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden the viewer does not decide it
	 * @throws Refused already decided, or above Available in a year it touches
	 */
	public function approve(string $viewer, int $id): array {
		return $this->decide($viewer, $id, StepKind::Approved, null);
	}

	/**
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden the viewer does not decide it
	 * @throws Refused no reason, already decided, or the Rule version in force forbids rejecting Annual leave
	 */
	public function reject(string $viewer, int $id, string $reason): array {
		return $this->decide($viewer, $id, StepKind::Rejected, $reason);
	}

	/**
	 * «Por registrar»: the approved Requests, the Director's pending ones, which wait for their
	 * outside document, and the confirmed Cancellations, oldest first, for HR to register.
	 *
	 * @return list<RecursosHumanosRequest>
	 * @throws Forbidden the viewer is not an HR officer
	 */
	public function toRegister(string $viewer): array {
		$this->hr($viewer);
		$outside = array_values(array_filter($this->requests->inStates([RequestState::Pending->value]), fn (Request $request): bool => $this->outside($request)));
		return $this->views($viewer, self::oldestFirst(self::oldestFirst($this->requests->inStates([RequestState::Approved->value]), $outside),
			$this->requests->inStates([RequestState::Registered->value], CancellationState::Confirmed->value)));
	}

	/**
	 * HR registers an approved Request: it takes the next folio, one use Movement per year it
	 * touches takes its days off that year's Balance, and the person hears of it. An Accumulation
	 * writes no Movement.
	 *
	 * @return RecursosHumanosRequest
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such Request
	 * @throws Refused not approved, already registered, its Cancellation is confirmed, or the
	 *                 Director's, which takes the outside document
	 */
	public function register(string $viewer, int $id): array {
		return $this->registers($viewer, $id, null);
	}

	/**
	 * HR registers the Director's pending Request, decided outside the app, with the outside
	 * document's number and date, as register() does an approved one.
	 *
	 * @return RecursosHumanosRequest
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such Request
	 * @throws Refused not the Director's pending Request, already registered, or the number or
	 *                 the date is missing or wrong
	 */
	public function registerOutside(string $viewer, int $id, string $documentNumber, string $documentDate): array {
		return $this->registers($viewer, $id, [$documentNumber, $documentDate]);
	}

	/**
	 * @param array{string, string}|null $document the outside document's number and date, for the Director's Request
	 * @return RecursosHumanosRequest
	 */
	private function registers(string $viewer, int $id, ?array $document): array {
		$this->hr($viewer);
		$request = $this->atomic(function () use ($id, $viewer, $document): Request {
			// The row lock makes a registration wait for an adjustment being saved and then take its
			// days; a second HR officer finds the Request Registered and is refused.
			$request = $this->requests->lock($id) ?? throw new DoesNotExistException(self::NO_REQUEST);
			$state = $request->getState();
			if ($state === RequestState::Registered->value) {
				throw new Refused(self::REGISTERED);
			}
			if ($request->getCancellation() === CancellationState::Confirmed->value) {
				throw new Refused(self::CANCELLATION_CONFIRMED);
			}
			$outside = $state === RequestState::Pending->value && $this->outside($request);
			if ($document === null && $outside) {
				throw new Refused(self::OUTSIDE);
			}
			if ($document === null && $state !== RequestState::Approved->value) {
				throw new Refused(self::NOT_APPROVED);
			}
			if ($document !== null) {
				if (!$outside) {
					throw new Refused(self::NOT_OUTSIDE);
				}
				[$number, $date] = $this->deciders->outsideDocument(...$document);
				$request->setDocumentNumber($number);
				$request->setDocumentDate($date);
			}
			if (!$this->requests->move($id, $state, RequestState::Registered->value)) {
				throw new Refused(self::REGISTERED);
			}
			$request->setState(RequestState::Registered->value);
			$request->setFolio($this->requests->nextFolio($request->getId()));
			$this->requests->update($request);
			$type = $this->typeOf($request);
			foreach ($type->keepsBalance() ? $this->takes($request) : [] as $line) {
				$first = max($request->getStartsOn(), $line['year'] . '-01-01');
				$left = $line['days'];
				// The days a Year close carried over, or an Initial load set, are taken first, oldest first.
				foreach ($this->ledger->carried($this->ledger->of($request->getUid()), $type, $line['year']) as $carried) {
					if ($left <= 0) {
						break;
					}
					$taken = min($left, $carried['balance']);
					$this->writeMovement($request, $viewer, MovementKind::Use, $first, -$taken, self::USE, $carried['period']);
					$left -= $taken;
				}
				if ($left > 0 || $left === $line['days']) {
					$this->writeMovement($request, $viewer, MovementKind::Use, $first, -$left, self::USE);
				}
			}
			$this->steps->insert($this->step($request, StepKind::Registered, $viewer, null, null, null));
			// The Receipt holds the Request as registered: a failed rendering registers nothing.
			$view = $this->views($viewer, [$request])[0];
			$this->receipts->file($viewer, $view, $view['kind'] === RequestKind::Accumulation->value || !$type->keepsBalance() ? []
				: $this->available($request->getUid(), $type, $view['years'], [], null));
			return $request;
		}, $this->db);

		$this->notices->registered($request, $this->accounts->name($viewer));
		$this->registered($request);
		return $this->one($viewer, $id);
	}

	/**
	 * HR records a person's Sick leave by its dates alone: Registered at once, counted in the unit
	 * its Rule version gives, with no Movement. Over a Registered Annual leave it gives no day
	 * back, and its trail says so by the establishment rule it cites (ADR 0005).
	 *
	 * @return RecursosHumanosRequest
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException $for is nobody with a record
	 * @throws Refused a malformed date, or the last day before the first
	 */
	public function recordSickLeave(string $viewer, string $for, string $from, string $to, string $givenNames, string $surnames): array {
		if (!$this->access->writes($viewer)) {
			throw new Forbidden(self::NOT_HR_SICK_LEAVE);
		}
		$type = Absence::SickLeave;
		$count = $this->countOf($from, $to, $this->ledger->unit($type, $from), null, null);
		$signature = self::writtenSignature($givenNames, $surnames);
		$uid = $this->entrant($viewer, $for);

		$request = $this->atomic(function () use ($viewer, $uid, $type, $count, $from, $to, $signature): Request {
			// The person's Requests are written one after the other, this Sick leave among them.
			$this->people->lock($uid) ?? throw new DoesNotExistException(self::NO_ENTRANT);
			$cited = $this->cite($type, $from, $to, null);
			$overlapped = [];
			foreach ($this->requests->of($uid) as $other) {
				if ($other->getLeaveType() === LegalLeaveType::AnnualLeave->value && $other->getState() === RequestState::Registered->value
					&& $other->getStartsOn() <= $to && $other->getEndsOn() >= $from) {
					$overlapped[] = sprintf(self::FOLIO_RANGE, (int)$other->getFolio(), Spanish::range($other->getStartsOn(), $other->getEndsOn()));
				}
			}
			$note = null;
			if ($overlapped !== []) {
				$rule = $this->rules->at(RuleBook::SICK_LEAVE_ANNUAL_LEAVE, $from);
				if ($rule->value()['suspendsAnnualLeave'] !== false) {
					throw new LogicException('The app ships no reading in which a Sick leave suspends Annual leave');
				}
				$cited[] = ['rule' => $rule->getRuleId(), 'version' => $rule->getVersion()];
				$note = sprintf(self::OVER_ANNUAL_LEAVE, implode('; ', $overlapped), $rule->getTitle());
			}
			$request = new Request();
			$request->setUid($uid);
			$request->setLeaveType($type->id());
			$request->setKind(RequestKind::Leave->value);
			$request->setStartsOn($from);
			$request->setEndsOn($to);
			$request->setDays($count['days']);
			$request->setState(RequestState::Registered->value);
			$request->setRuleVersions(json_encode($cited, JSON_THROW_ON_ERROR));
			$request->setEnteredBy($uid === $viewer ? null : $viewer);
			self::sign($request, $signature);
			$this->requests->insert($request);
			$this->steps->insert($this->step($request, StepKind::Registered, $viewer, null, null, $note));
			return $request;
		}, $this->db);
		$this->registered($request);
		return $this->one($viewer, $request->getId());
	}

	/**
	 * The decider acknowledges an Absence notice: it leaves their «Por decidir», and nobody
	 * decides anything.
	 *
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden the viewer does not decide the person's Requests
	 * @throws Refused it is no Absence notice waiting to be acknowledged
	 */
	public function acknowledge(string $viewer, int $id): array {
		$request = $this->atomic(function () use ($viewer, $id): Request {
			$request = $this->lockedVisible($viewer, $id);
			$this->decider($viewer, $request);
			if ($request->getState() !== RequestState::Informed->value) {
				throw new Refused(self::NOT_INFORMED);
			}
			$request->setState(RequestState::Acknowledged->value);
			$this->requests->update($request);
			$this->steps->insert($this->step($request, StepKind::Acknowledged, $viewer, null, null, null));
			return $request;
		}, $this->db);

		$this->notices->acknowledged($request);
		$this->events->request(RequestAcknowledged::class, $request);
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
			$reason = Reason::required($reason, self::ADJUSTMENT_REASON);
			$most = $this->workingDays->count($request->getStartsOn(), $request->getEndsOn(), Unit::Corridos->value)['days'];
			if ($days <= 0 || $days > $most || !Measure::inHalfSteps($days)) {
				throw new Refused(sprintf(self::ADJUSTMENT_RANGE, Spanish::number($most)));
			}
			$type = $this->typeOf($request);
			$available = $type->keepsBalance() ? $this->available($request->getUid(), $type, $years, $this->requests->of($request->getUid()), $id)[0] : null;
			if ($available !== null && $days > $available['available']) {
				throw new Refused(sprintf(self::ADJUSTMENT_ABOVE, $available['year'], Spanish::days($days, $this->unitOf($request)),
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
		$this->audit->log('Request %d days adjusted', $id);
		return $this->one($viewer, $id);
	}

	/**
	 * The person Withdraws a Request nobody has decided yet: it leaves no Movement, so Available
	 * frees its days, and its deciders hear of it.
	 *
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden it is someone else's
	 * @throws Refused it is decided
	 */
	public function withdraw(string $viewer, int $id): array {
		$request = $this->atomic(function () use ($viewer, $id): Request {
			$request = $this->theirs($viewer, $id);
			if ($request->getState() !== RequestState::Pending->value) {
				throw new Refused(self::NOT_PENDING);
			}
			$request->setState(RequestState::Withdrawn->value);
			$this->requests->update($request);
			$this->steps->insert($this->step($request, StepKind::Withdrawn, $viewer, null, null, null));
			return $request;
		}, $this->db);

		$this->notices->withdrawn($request, $this->accounts->name($viewer), $this->deciders->of($this->person($request)));
		$this->events->request(RequestWithdrawn::class, $request);
		return $this->one($viewer, $id);
	}

	/**
	 * The person asks for the Cancellation of an approved or Registered Request before its first
	 * day; its deciders hear of it.
	 *
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden it is someone else's
	 * @throws Refused a Sick leave, neither approved nor Registered, a Cancellation is already asked or confirmed, or its dates have started
	 */
	public function askCancellation(string $viewer, int $id): array {
		$request = $this->atomic(function () use ($viewer, $id): Request {
			$request = $this->theirs($viewer, $id);
			if ($request->getLeaveType() === Absence::SickLeave->value) {
				throw new Refused(self::SICK_LEAVE_CANCELLATION);
			}
			if (!in_array($request->getState(), [RequestState::Approved->value, RequestState::Registered->value], true)) {
				throw new Refused(self::NOT_CANCELLABLE);
			}
			if (in_array($request->getCancellation(), [CancellationState::Asked->value, CancellationState::Confirmed->value], true)) {
				throw new Refused(self::CANCELLATION_ASKED);
			}
			if ($request->getStartsOn() <= Day::today($this->time)) {
				throw new Refused(self::STARTED);
			}
			$request->setCancellation(CancellationState::Asked->value);
			$this->requests->update($request);
			$this->steps->insert($this->step($request, StepKind::CancellationAsked, $viewer, null, null, null));
			return $request;
		}, $this->db);

		$this->notices->cancellationAsked($request, $this->accounts->name($viewer), $this->deciders->of($this->person($request)));
		$this->events->request(RequestCancellationAsked::class, $request);
		return $this->one($viewer, $id);
	}

	/**
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden the viewer does not decide it
	 * @throws Refused no Cancellation is asked
	 */
	public function confirmCancellation(string $viewer, int $id): array {
		return $this->decideCancellation($viewer, $id, StepKind::CancellationConfirmed, null);
	}

	/**
	 * @return RecursosHumanosRequest
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden the viewer does not decide it
	 * @throws Refused no Cancellation is asked, or no reason or a long one
	 */
	public function notConfirmCancellation(string $viewer, int $id, string $reason): array {
		return $this->decideCancellation($viewer, $id, StepKind::CancellationNotConfirmed, $reason);
	}

	/**
	 * HR registers a confirmed Cancellation: the Request is Cancelled and, when it was Registered,
	 * each of its use Movements gets its days back by a cancellation Movement; the person hears
	 * of it.
	 *
	 * @return RecursosHumanosRequest
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such Request
	 * @throws Refused its Cancellation is not confirmed, or already registered
	 */
	public function registerCancellation(string $viewer, int $id): array {
		$this->hr($viewer);
		$request = $this->atomic(function () use ($viewer, $id): Request {
			$request = $this->requests->lock($id) ?? throw new DoesNotExistException(self::NO_REQUEST);
			if ($request->getState() === RequestState::Cancelled->value) {
				throw new Refused(self::CANCELLED);
			}
			if ($request->getCancellation() !== CancellationState::Confirmed->value) {
				throw new Refused(self::NOT_CONFIRMED);
			}
			$registered = $request->getState() === RequestState::Registered->value;
			$request->setState(RequestState::Cancelled->value);
			$this->requests->update($request);
			foreach ($registered ? $this->ledger->of($request->getUid()) : [] as $use) {
				if ($use->getRequestId() === $id && $use->getKind() === MovementKind::Use->value) {
					$this->writeMovement($request, $viewer, MovementKind::Cancellation, $use->getEffectiveOn(), -$use->getQuantity(), self::CANCELLATION, $use->getPeriodYear());
				}
			}
			$this->steps->insert($this->step($request, StepKind::CancellationRegistered, $viewer, null, null, null));
			return $request;
		}, $this->db);

		$this->notices->cancelled($request, $this->accounts->name($viewer));
		$this->events->request(RequestCancellationRegistered::class, $request);
		$this->audit->log('Request %d cancellation registered', $id);
		return $this->one($viewer, $id);
	}

	/**
	 * «Personal › Totales»: the days of each Leave type in the current month or year, in the order
	 * «Nueva solicitud» lists them: asked (every Request but a withdrawn one), approved (approved
	 * or Registered), Registered, and pending (waiting for a decision). Each Request counts the
	 * days of its range inside the period; days HR adjusted count in the period of its first day.
	 * A Sick leave is left out, and with $jefatura, so is everyone whose Jefatura is someone else.
	 *
	 * @return array{period: 'month'|'year', from: string, to: string, totals: list<RecursosHumanosTotal>}
	 * @throws Forbidden the viewer is neither an HR officer nor an Overview group member
	 * @throws Refused the period is neither 'month' nor 'year'
	 */
	public function totals(string $viewer, string $period, ?string $jefatura): array {
		if (!$this->access->readsEveryone($viewer)) {
			throw new Forbidden(self::NOT_READER);
		}
		return $this->tally($period, $jefatura);
	}

	/**
	 * The totals() of $period, read by no one in particular: what the Record sheet's «Totales» writes.
	 *
	 * @return array{period: 'month'|'year', from: string, to: string, totals: list<RecursosHumanosTotal>}
	 * @throws Refused the period is neither 'month' nor 'year'
	 */
	public function tally(string $period, ?string $jefatura): array {
		$today = Day::today($this->time);
		[$from, $to] = match ($period) {
			'month' => [substr($today, 0, 8) . '01', (new DateTimeImmutable($today))->format('Y-m-t')],
			'year' => [Day::year($today) . '-01-01', Day::year($today) . '-12-31'],
			default => throw new Refused(self::PERIOD),
		};
		$totals = [];
		foreach ($this->offered() as $type) {
			$totals[$type->id()] = ['leaveType' => $type->id(), 'leaveTypeTitle' => $type->title(), 'measure' => $type->measure()->value,
				'asked' => 0.0, 'approved' => 0.0, 'registered' => 0.0, 'pending' => 0.0];
		}
		$led = null;
		if ($jefatura !== null && $jefatura !== '') {
			$led = [];
			foreach ($this->people->all() as $person) {
				if ($person->getJefatura() === $jefatura) {
					$led[$person->getUid()] = true;
				}
			}
		}
		foreach ($this->requests->during($from, $to) as $request) {
			$state = RequestState::from($request->getState());
			if ($state === RequestState::Withdrawn || $request->getLeaveType() === Absence::SickLeave->value
				|| ($led !== null && !isset($led[$request->getUid()]))) {
				continue;
			}
			$days = $this->daysWithin($request, $from, $to);
			$columns = ['asked' => true, 'approved' => $state === RequestState::Approved || $state === RequestState::Registered,
				'registered' => $state === RequestState::Registered, 'pending' => $state === RequestState::Pending];
			foreach (array_keys(array_filter($columns)) as $column) {
				$totals[$request->getLeaveType()][$column] += $days;
			}
		}
		return ['period' => $period, 'from' => $from, 'to' => $to, 'totals' => array_values($totals)];
	}

	/** @return array<int, array<string, float>> the days of the person's Requests in flight, by year, then by Leave type */
	public function inFlight(string $uid): array {
		return $this->inFlightOf($this->requests->of($uid), null);
	}

	/**
	 * The days a Registered Request takes in each year, counted afresh by the Rule book as it
	 * reads now: what a Recount offer compares (Recount::late). Null for
	 * one that is not Registered, an Accumulation, and one a holiday Recount does not count again
	 * either (recounts()).
	 *
	 * @return array<int, float>|null by year
	 */
	public function countedNow(int $id): ?array {
		$request = $this->requests->byId($id);
		if ($request === null || $request->getState() !== RequestState::Registered->value || $request->getKind() === RequestKind::Accumulation->value
			|| !$this->recounts($request)) {
			return null;
		}
		$count = $this->countOf($request->getStartsOn(), $request->getEndsOn(), $this->unitOf($request), null, Half::tryFrom((string)$request->getHalf()));
		return array_column($count['years'], 'days', 'year');
	}

	/**
	 * The holiday Recount (recursos-humanos#1, Recount; stories 18, 64): applies $change to the
	 * Public holiday list and, in the same transaction, counts again each Request that covers
	 * $day, unless it ended (rejected, withdrawn, Cancelled), is a Sick leave (ADR 0005), is in
	 * hours or has days HR adjusted. Its days follow the new count, so they stay the sum of its
	 * years; a Registered one that keeps a Balance gets each year's difference by holiday return
	 * Movements, in the reverse of the order its registration took the days: this year's period,
	 * then the carried periods, newest first, each up to what its use took. The person hears of
	 * it, and every HR officer too when a Movement was written.
	 *
	 * @param callable(): void $change the change to the list on $day
	 * @param string|null $actor the HR officer who changed the list; null for the holiday refresh
	 * @param string|null $holiday the new holiday's name; null when $change removed it
	 * @return int how many Requests' days changed
	 */
	public function recount(string $day, callable $change, ?string $actor, ?string $holiday): int {
		$recounted = $this->atomic(function () use ($day, $change, $actor): array {
			$covering = [];
			foreach ($this->requests->during($day, $day) as $found) {
				// Each row is locked before it is read again and counted, so a registration or an
				// adjustment waits for the Recount.
				$request = $this->requests->lock($found->getId());
				if ($request !== null && $this->recounts($request)) {
					$covering[] = [$request, $this->count($request)];
				}
			}
			$change();
			$this->workingDays->forget();
			$this->counts = [];
			$recounted = [];
			foreach ($covering as [$request, $before]) {
				$after = $this->count($request);
				if ($after['days'] === $before['days']) {
					continue;
				}
				$request->setDays($request->getDays() + $after['days'] - $before['days']);
				$this->requests->update($request);
				$returned = false;
				if ($request->getState() === RequestState::Registered->value && $this->typeOf($request)->keepsBalance()) {
					$now = array_column($after['years'], 'days', 'year');
					foreach (array_column($before['years'], 'days', 'year') as $year => $days) {
						$back = $days - ($now[$year] ?? 0.0);
						if ($back !== 0.0) {
							$first = max($request->getStartsOn(), "$year-01-01");
							$label = $back > 0 ? self::HOLIDAY_RETURN : self::HOLIDAY_TAKEN;
							$left = abs($back);
							// The reverse of the order registers took the days in: this year's use, then the carried uses, newest period first.
							foreach ($this->usesOn($request, $first) as $use) {
								$part = min($left, -$use->getQuantity());
								if ($part > 0) {
									$this->writeMovement($request, $actor, MovementKind::HolidayReturn, $first, $back > 0 ? $part : -$part, $label, $use->getPeriodYear());
									$left -= $part;
								}
							}
							if ($left > 0) {
								$this->writeMovement($request, $actor, MovementKind::HolidayReturn, $first, $back > 0 ? $left : -$left, $label);
							}
							$returned = true;
						}
					}
				}
				$recounted[] = [$request, $returned];
			}
			return $recounted;
		}, $this->db);

		$officers = $this->access->hrOfficers();
		foreach ($recounted as [$request, $returned]) {
			$this->notices->recounted($request, $this->accounts->name($request->getUid()), $day, $holiday, $this->unitOf($request), $returned, $returned ? $officers : []);
			$this->events->request(RequestRecounted::class, $request);
			$this->audit->log('Request %d recounted', $request->getId());
		}
		return count($recounted);
	}

	/** @return RecursosHumanosRequest */
	private function decide(string $viewer, int $id, StepKind $kind, ?string $reason): array {
		[$request, $decider] = $this->atomic(function () use ($viewer, $id, $kind, &$reason): array {
			// A correction of the person's Balance waits for the approval's check of Available, as asks do.
			$this->people->lock((string)$this->requests->byId($id)?->getUid());
			$request = $this->lockedVisible($viewer, $id);
			$decider = $this->decider($viewer, $request);
			if ($request->getState() !== RequestState::Pending->value) {
				throw new Refused(self::DECIDED);
			}
			if ($kind === StepKind::Approved) {
				$this->mustFit($request);
			}
			$delegation = $this->delegation($decider);
			$cited = $request->cited();
			if ($decider->chained) {
				$chain = $this->deciders->chain();
				$cited[] = ['rule' => $chain->getRuleId(), 'version' => $chain->getVersion()];
			}
			if ($kind === StepKind::Rejected) {
				$reason = Reason::required($reason, self::REASON);
				if ($request->getLeaveType() === LegalLeaveType::AnnualLeave->value) {
					$rule = $this->rules->at(RuleBook::ANNUAL_LEAVE_REJECTION, Day::today($this->time));
					if ($rule->value()['rejectable'] !== true) {
						throw new Refused(self::NOT_REJECTABLE);
					}
					$cited[] = ['rule' => $rule->getRuleId(), 'version' => $rule->getVersion()];
				}
			}

			$state = $kind === StepKind::Approved ? RequestState::Approved : RequestState::Rejected;
			// Another decider may have got there first.
			if (!$this->requests->move($request->getId(), RequestState::Pending->value, $state->value)) {
				throw new Refused(self::DECIDED);
			}
			$request->setState($state->value);
			if ($cited !== $request->cited()) {
				$request->setRuleVersions(json_encode($cited, JSON_THROW_ON_ERROR));
				$this->requests->update($request);
			}
			$this->steps->insert($this->step($request, $kind, $viewer, $decider, $delegation?->getId(), $reason));
			return [$request, $decider];
		}, $this->db);

		$this->notices->decided($request, $this->accounts->name($viewer), $kind, $decider->capacity,
			$decider->standsInFor === null ? null : $this->accounts->name($decider->standsInFor), $reason);
		$this->events->request(RequestDecided::class, $request);
		$this->audit->log('Request %d %s', $id, $kind->value);
		return $this->one($viewer, $id);
	}

	/**
	 * Refuses to approve a Request above Available in any year it touches (CONTEXT.md), which a
	 * correction of the Balance after the ask can bring about.
	 *
	 * @throws Refused above Available
	 */
	private function mustFit(Request $request): void {
		$type = $this->typeOf($request);
		if (!$type->keepsBalance()) {
			return;
		}
		$years = $this->takes($request);
		foreach ($this->available($request->getUid(), $type, $years, $this->requests->of($request->getUid()), $request->getId()) as $i => $line) {
			if ($years[$i]['days'] > $line['available']) {
				throw new Refused(sprintf(self::ABOVE_AVAILABLE, $line['year']));
			}
		}
	}

	/**
	 * The decider confirms the asked Cancellation, or does not confirm it with a reason the person
	 * hears; either way it leaves their «Por decidir».
	 *
	 * @return RecursosHumanosRequest
	 */
	private function decideCancellation(string $viewer, int $id, StepKind $kind, ?string $reason): array {
		$request = $this->atomic(function () use ($viewer, $id, $kind, &$reason): Request {
			$request = $this->lockedVisible($viewer, $id);
			$decider = $this->decider($viewer, $request);
			if ($request->getCancellation() !== CancellationState::Asked->value) {
				throw new Refused(self::NO_CANCELLATION);
			}
			$delegation = $this->delegation($decider);
			if ($kind === StepKind::CancellationNotConfirmed) {
				$reason = Reason::required($reason, self::CANCELLATION_REASON);
			}
			$request->setCancellation(($kind === StepKind::CancellationConfirmed ? CancellationState::Confirmed : CancellationState::NotConfirmed)->value);
			$this->requests->update($request);
			$this->steps->insert($this->step($request, $kind, $viewer, $decider, $delegation?->getId(), $reason));
			return $request;
		}, $this->db);

		$this->notices->cancellationDecided($request, $this->accounts->name($viewer), $kind, $reason);
		$confirmed = $kind === StepKind::CancellationConfirmed;
		$this->events->request($confirmed ? RequestCancellationConfirmed::class : RequestCancellationNotConfirmed::class, $request);
		$this->audit->log($confirmed ? 'Request %d cancellation confirmed' : 'Request %d cancellation not confirmed', $id);
		return $this->one($viewer, $id);
	}

	/** A Request just Registered: RequestRegistered tells whoever listens, and the audit log keeps it. */
	private function registered(Request $request): void {
		$this->events->request(RequestRegistered::class, $request);
		$this->audit->log('Request %d registered', $request->getId());
	}

	/**
	 * Who decides the Request, when the viewer is among them.
	 *
	 * @throws DoesNotExistException the person has no record
	 * @throws Forbidden the viewer does not decide it
	 */
	private function decider(string $viewer, Request $request): Decider {
		$decider = $this->deciders->of($this->person($request));
		if (!$decider->includes($viewer)) {
			throw new Forbidden(self::NOT_DECIDER);
		}
		return $decider;
	}

	/**
	 * The Delegation a Jefatura or their Stand-in decides by; null for any other decider.
	 */
	private function delegation(Decider $decider): ?Delegation {
		return $decider->capacity === Capacity::Delegation || $decider->capacity === Capacity::StandIn
			? $this->deciders->delegation() : null;
	}

	/** Whether the Request is the Director's own, decided outside the app. */
	private function outside(Request $request): bool {
		$person = $this->people->byUid($request->getUid());
		return $person !== null && $this->deciders->of($person)->capacity === Capacity::External;
	}

	/** @throws DoesNotExistException the Request's person has no record */
	private function person(Request $request): Person {
		return $this->people->byUid($request->getUid()) ?? throw new DoesNotExistException(self::NO_REQUEST);
	}

	/**
	 * The Request, its row locked until the transaction ends, when it is the viewer's own.
	 *
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 * @throws Forbidden the viewer reads it, but it is someone else's
	 */
	private function theirs(string $viewer, int $id): Request {
		$request = $this->lockedVisible($viewer, $id);
		if ($request->getUid() !== $viewer) {
			throw new Forbidden(self::NOT_THEIRS);
		}
		return $request;
	}

	/**
	 * Writes a Movement of the Request's on $first, the first day of its range in one year, by the
	 * Rule version in force that day, labelled by its folio and that year's part of the range; in
	 * $period when it is an earlier period's, otherwise in $first's year.
	 */
	private function writeMovement(Request $request, ?string $viewer, MovementKind $kind, string $first, float $quantity, string $label, ?int $period = null): void {
		$type = $this->typeOf($request);
		$last = min($request->getEndsOn(), Day::year($first) . '-12-31');
		$movement = $this->ledger->movement($request->getUid(), $type, $kind, $first, $quantity, $this->rules->at($type->rule(), $first),
			sprintf($label, (int)$request->getFolio(), $type->title(), Spanish::range($first, $last)));
		$movement->setActor($viewer);
		$movement->setRequestId($request->getId());
		if ($period !== null) {
			$movement->setPeriodYear($period);
		}
		$this->ledger->write($movement);
	}

	/**
	 * @return list<Movement> the Request's use Movements dated $first, the first day of its range in
	 *                        one year, newest period first
	 */
	private function usesOn(Request $request, string $first): array {
		$uses = array_values(array_filter($this->ledger->of($request->getUid()), static fn (Movement $use): bool => $use->getRequestId() === $request->getId()
			&& $use->getKind() === MovementKind::Use->value && $use->getEffectiveOn() === $first));
		usort($uses, static fn (Movement $a, Movement $b): int => $b->getPeriodYear() <=> $a->getPeriodYear());
		return $uses;
	}

	/**
	 * @param list<Request> $some
	 * @param list<Request> $others
	 * @return list<Request> both lists in one, oldest first
	 */
	private static function oldestFirst(array $some, array $others): array {
		$all = array_merge($some, $others);
		usort($all, static fn (Request $a, Request $b): int => $a->getId() <=> $b->getId());
		return $all;
	}

	/**
	 * What a send would refuse on, Available in each year the range touches, and the warnings.
	 *
	 * @param RecursosHumanosCount $count
	 * @return array{list<string>, list<RecursosHumanosAvailable>, list<string>}
	 */
	private function check(string $uid, LeaveType $type, Unit $unit, array $count, string $from, string $to): array {
		if ($type === Absence::SickLeave) {
			return [[self::SICK_LEAVE_BY_HR], [], []];
		}
		$person = $this->people->byUid($uid);
		$refusal = $this->standing($person, $type, $from, $to);
		if ($person === null || $refusal !== null) {
			return [[$refusal ?? self::NO_RECORD], [], []];
		}

		$errors = $type->needsApproval() && $this->nobody($person) ? [self::NOBODY] : [];
		if ($count['days'] <= 0) {
			$errors[] = self::NO_DAYS;
		}
		$theirs = $this->requests->of($uid);
		foreach ($theirs as $other) {
			if ($other->getKind() === RequestKind::Leave->value && RequestState::from($other->getState())->inFlight()
				&& $other->getStartsOn() <= $to && $other->getEndsOn() >= $from) {
				$errors[] = sprintf(self::OVERLAP, mb_strtolower($this->typeOf($other)->title()),
					Spanish::range($other->getStartsOn(), $other->getEndsOn()));
				break;
			}
		}
		$available = $type->keepsBalance() ? $this->available($uid, $type, $count['years'], $theirs, null) : [];
		foreach ($available as $i => $year) {
			$asked = $count['years'][$i]['days'];
			if ($asked > $year['available']) {
				$errors[] = sprintf(self::ABOVE, $year['year'], Spanish::quantity($asked, $type->measure(), $unit), Spanish::number(max(0.0, $year['available'])),
					Spanish::number($year['balance']), $year['inFlight'] > 0 ? sprintf(self::ABOVE_IN_FLIGHT, Spanish::number($year['inFlight'])) : '');
			}
		}
		if ($type === LegalLeaveType::UnpaidLeave) {
			array_push($errors, ...$this->unpaidAbove($theirs, $count, $from));
		}
		return [$errors, $available, [...($type === LegalLeaveType::Marriage ? $this->notice($from) : []),
			...$this->blockWarnings($type, $count['years'], $available, $theirs, null)]];
	}

	/** Why the person cannot ask for days of $type from $from to $to at all; null when they can. */
	private function standing(?Person $person, LeaveType $type, string $from, string $to): ?string {
		if ($person === null) {
			return self::NO_RECORD;
		}
		$lines = $this->regimes->of($person->getUid());
		$today = Day::today($this->time);
		// A Leave type that keeps no Balance waits for no day HR has yet to set (#114).
		if ($type->keepsBalance() && $this->grants->missing($person, $lines, $today) !== []) {
			return sprintf(self::MISSING_DAYS, Day::year($today));
		}
		// An Absence notice is for honorarios only, and every other Leave type for the Estatuto APS only.
		$regime = $type === Absence::Notice ? Regime::Honorarios : Regime::EstatutoAps;
		if (Regime::inForce($lines, $from) !== $regime || Regime::inForce($lines, $to) !== $regime) {
			return $type === Absence::Notice ? self::NOT_HONORARIOS : self::HONORARIOS;
		}
		$annualLeaveFrom = $this->grants->annualLeaveFrom($person);
		if ($type === LegalLeaveType::AnnualLeave && $from < $annualLeaveFrom) {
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
		if ($type !== LegalLeaveType::AnnualLeave) {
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
			if ($request->getId() === $except || $request->getLeaveType() !== LegalLeaveType::AnnualLeave->value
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
	 * the days left after the Requests in flight, in the unit Annual leave counts in; refused without a record that may ask Annual
	 * leave today, without a decider, with no day left, or once one is in flight or registered.
	 *
	 * @return RecursosHumanosAccumulationPreview
	 */
	private function accumulation(string $uid): array {
		$today = Day::today($this->time);
		$year = Day::year($today);
		$unit = $this->ledger->unit(LegalLeaveType::AnnualLeave, "$year-12-31")->value;
		$person = $this->people->byUid($uid);
		$refusal = $this->standing($person, LegalLeaveType::AnnualLeave, $today, $today);
		if ($person === null || $refusal !== null) {
			return ['year' => $year, 'days' => 0.0, 'unit' => $unit, 'errors' => [$refusal ?? self::NO_RECORD], 'warnings' => []];
		}
		$theirs = $this->requests->of($uid);
		$movements = $this->ledger->of($uid);
		$days = $this->ledger->balance($movements, $year, LegalLeaveType::AnnualLeave, $this->inFlightOf($theirs, null)[$year] ?? [])['available'];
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
		return ['year' => $year, 'days' => max(0.0, $days), 'unit' => $unit, 'errors' => $errors, 'warnings' => $this->oldestLapses($movements, $year)];
	}

	/**
	 * What an Accumulation of $year's Annual leave warns of: each earlier period still open in
	 * $year that its close would not keep, since no more periods than the Accumulation rule allows
	 * are kept (story 12).
	 *
	 * @param list<Movement> $movements the person's
	 * @return list<string>
	 */
	private function oldestLapses(array $movements, int $year): array {
		$warnings = [];
		foreach ($this->ledger->carried($movements, LegalLeaveType::AnnualLeave, $year) as $carried) {
			if (!$this->ledger->accumulationKeeps($carried['period'], $year)) {
				$warnings[] = sprintf(self::OLDEST_LAPSES, $carried['period'], Spanish::day("$year-12-31"), $this->ledger->accumulationPeriods($year));
			}
		}
		return $warnings;
	}

	/**
	 * The years in which the person's unpaid leave in flight or Registered, with these days, goes
	 * above the days its Rule version allows in a year.
	 *
	 * @param list<Request> $theirs the person's Requests
	 * @param RecursosHumanosCount $count
	 * @return list<string>
	 */
	private function unpaidAbove(array $theirs, array $count, string $from): array {
		$taken = [];
		foreach ($theirs as $other) {
			$state = RequestState::from($other->getState());
			if ($other->getLeaveType() === LegalLeaveType::UnpaidLeave->value && ($state->inFlight() || $state === RequestState::Registered)) {
				foreach ($this->takes($other) as $line) {
					$taken[$line['year']] = ($taken[$line['year']] ?? 0.0) + $line['days'];
				}
			}
		}
		$errors = [];
		foreach ($count['years'] as $line) {
			$terms = $this->ledger->terms(LegalLeaveType::UnpaidLeave, max($from, $line['year'] . '-01-01'));
			$unit = Unit::from($terms['unit']);
			$total = ($taken[$line['year']] ?? 0.0) + $line['days'];
			if ($total > $terms['days']) {
				$errors[] = sprintf(self::UNPAID_ABOVE, $line['year'], Spanish::days($total, $unit), Spanish::days((float)$terms['days'], $unit));
			}
		}
		return $errors;
	}

	/** @return list<string> the warning (story 13) when marriage or civil union starts fewer days ahead than its rule's notice */
	private function notice(string $from): array {
		$days = (int)$this->ledger->terms(LegalLeaveType::Marriage, $from)['noticeDays'];
		return $from < Day::after(Day::today($this->time), $days)
			? [sprintf(self::NOTICE, LegalLeaveType::Marriage->title(), $days, Spanish::day($from))] : [];
	}

	/**
	 * The last day of the range: a fixed-length Leave type's is the day its rule's days run out,
	 * and another typed one is refused; an hour-based type's is its first; any other type's is
	 * the one asked for.
	 *
	 * @throws Refused
	 */
	private function lastDay(LeaveType $type, ?Relationship $kin, string $from, string $to): string {
		if ($type->measure() === Measure::Hours) {
			return $to === '' || $to === $from ? $from : throw new Refused(self::ONE_DAY);
		}
		if (!$type->fixedLength()) {
			return $to;
		}
		$terms = $this->ledger->terms($type, $from, $kin);
		$unit = Unit::from($terms['unit']);
		$end = $this->workingDays->end($from, (int)$terms['days'], $unit->value);
		if ($to !== '' && $to !== $end) {
			throw new Refused(sprintf(self::FIXED_END, $type->title(), Spanish::days((float)$terms['days'], $unit), Spanish::day($from), Spanish::day($end)));
		}
		return $end;
	}

	/** @return array{unit: string, days: ?float} a Leave type's unit and, for a fixed-length one, its days, as its rule says on $day */
	private function length(LeaveType $type, string $day, ?Relationship $kin): array {
		$terms = $this->ledger->terms($type, $day, $kin);
		return ['unit' => $terms['unit'], 'days' => $type->fixedLength() ? (float)$terms['days'] : null];
	}

	/**
	 * The person a Request is for: the viewer, or the person $for when the viewer may enter it.
	 *
	 * @throws DoesNotExistException $for is nobody the viewer may enter a Request for
	 */
	private function entrant(string $viewer, ?string $for): string {
		if ($for === null || $for === '') {
			return $viewer;
		}
		$person = $this->people->byUid($for);
		if ($person === null || ($person->getUid() !== $viewer && !$this->entersFor($viewer, $person))) {
			throw new DoesNotExistException(self::NO_ENTRANT);
		}
		return $person->getUid();
	}

	/** Whether the viewer enters Requests on the person's behalf: an HR officer for anyone, a Jefatura for their people. */
	private function entersFor(string $viewer, Person $person): bool {
		return $this->access->writes($viewer) || $person->getJefatura() === $viewer;
	}

	/**
	 * Available in each of $years for days of $type: the Balance, with the earlier periods still
	 * open in that year, minus the days of the person's Requests in flight, $except left out; a
	 * later year's Balance adds what its Year close will grant on 1 January.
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
			$ahead = $year > $thisYear && $person !== null ? $this->grants->ahead($person, $this->regimes->of($uid), "$year-01-01")[$type->id()] ?? 0.0 : 0.0;
			$balance = $this->ledger->balance($movements, $year, $type)['balance'] + $ahead
				+ array_sum(array_column($this->ledger->carried($movements, $type, $year), 'balance'));
			$days = $inFlight[$year][$type->id()] ?? 0.0;
			$lines[] = ['year' => $year, 'balance' => $balance, 'inFlight' => $days, 'available' => $balance - $days];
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
	 *                              day as 0,5; an hour-based one's, in its hours; an Accumulation, its
	 *                              days in its year, none counted
	 */
	private function count(Request $request): array {
		if ($request->getKind() === RequestKind::Accumulation->value) {
			return ['days' => $request->getDays(), 'counted' => [], 'skipped' => [], 'years' => [['year' => Day::year($request->getEndsOn()), 'days' => $request->getDays()]]];
		}
		return $this->counts[$request->getId()] ??= $this->countOf($request->getStartsOn(), $request->getEndsOn(), $this->unitOf($request),
			$this->typeOf($request)->measure() === Measure::Hours ? $request->getDays() : null, Half::tryFrom((string)$request->getHalf()));
	}

	/**
	 * A range counted in $unit; with $hours, the day it counts takes those hours instead, and a
	 * half day counts 0,5.
	 *
	 * @return RecursosHumanosCount
	 */
	private function countOf(string $from, string $to, Unit $unit, ?float $hours, ?Half $half): array {
		$count = $this->workingDays->count($from, $to, $unit->value);
		if ($hours !== null && $count['days'] > 0) {
			return ['days' => $hours, 'years' => [['year' => Day::year($from), 'days' => $hours]]] + $count;
		}
		if ($half !== null) {
			$count['days'] /= 2;
			$count['years'] = array_map(static fn (array $line): array => ['year' => $line['year'], 'days' => $line['days'] / 2], $count['years']);
		}
		return $count;
	}

	/** @return list<LeaveType> the Leave types «Nueva solicitud» offers, in its order: the Rule book's, then the Absence notice */
	private function offered(): array {
		return [...$this->rules->leaveTypes(), Absence::Notice];
	}

	/** Whether a change to the Public holiday list counts the Request again: not ended, nor a Sick leave, nor in hours, nor with days HR adjusted. */
	private function recounts(Request $request): bool {
		return !in_array(RequestState::from($request->getState()), [RequestState::Rejected, RequestState::Withdrawn, RequestState::Cancelled], true)
			&& $request->getLeaveType() !== Absence::SickLeave->value
			&& $request->getAdjustedDays() === null
			&& $this->typeOf($request)->measure() !== Measure::Hours;
	}

	/** The Request's days from $from to $to, both counted; days HR adjusted lie on its first day. */
	private function daysWithin(Request $request, string $from, string $to): float {
		$first = $request->getStartsOn();
		$adjusted = $request->getAdjustedDays();
		if ($adjusted !== null) {
			return $first >= $from && $first <= $to ? $adjusted : 0.0;
		}
		return $this->countOf(max($first, $from), min($request->getEndsOn(), $to), $this->unitOf($request),
			$this->typeOf($request)->measure() === Measure::Hours ? $request->getDays() : null, Half::tryFrom((string)$request->getHalf()))['days'];
	}

	/** The unit the Request's days count in: its Leave type's, a bereavement's by its relationship. */
	private function unitOf(Request $request): Unit {
		return $this->ledger->unit($this->typeOf($request), $request->getStartsOn(), Relationship::tryFrom((string)$request->getRelationship()));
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
		if (!$this->ledger->halves($type, $from)) {
			throw new Refused(sprintf(self::WHOLE_DAYS, $type->title()));
		}
		if ($from !== $to) {
			throw new Refused(self::ONE_HALF);
		}
		return $taken;
	}

	/**
	 * @return list<array{rule: string, version: int}> the versions of the type's rules in force on
	 *                                                 the range's first and last day, with the half-day rule's for a Legal
	 *                                                 leave type's half day
	 */
	private function cite(LeaveType $type, string $from, string $to, ?Half $half): array {
		$cited = [];
		foreach ([...$type->countedWith(), ...($half !== null && $type instanceof LegalLeaveType ? [RuleBook::HALF_DAYS] : [])] as $rule) {
			foreach ([$from, $to] as $day) {
				$version = $this->rules->at($rule, $day)->getVersion();
				$cited["$rule/$version"] = ['rule' => $rule, 'version' => $version];
			}
		}
		return array_values($cited);
	}

	/**
	 * A new Request of the person $uid, entered by $viewer, with its first step: pending before its
	 * decider; approved when its type needs no approval; informed for an Absence notice.
	 *
	 * @param list<array{rule: string, version: int}> $cited
	 * @param array{string, string} $signature the written signature's nombres and apellidos
	 */
	private function create(string $viewer, string $uid, LeaveType $type, RequestKind $kind, string $from, string $to, float $days, ?Half $half, ?Relationship $kin, ?string $comment, array $cited, array $signature): Request {
		$request = new Request();
		$request->setUid($uid);
		$request->setLeaveType($type->id());
		$request->setKind($kind->value);
		$request->setRelationship($kin?->value);
		$request->setStartsOn($from);
		$request->setEndsOn($to);
		$request->setDays($days);
		$request->setHalf($half?->value);
		$request->setState((match (true) {
			$type === Absence::Notice => RequestState::Informed,
			$type->needsApproval() => RequestState::Pending,
			default => RequestState::Approved,
		})->value);
		$request->setComment($comment);
		$request->setRuleVersions(json_encode($cited, JSON_THROW_ON_ERROR));
		$request->setEnteredBy($uid === $viewer ? null : $viewer);
		$request->setLate($from < Day::today($this->time));
		self::sign($request, $signature);
		$this->requests->insert($request);
		$this->steps->insert($this->step($request, $type === Absence::Notice ? StepKind::Informed : StepKind::Asked, $viewer, null, null, null));
		return $request;
	}

	/**
	 * RequestSubmitted tells whoever listens, and who decides the Request just asked hears of it:
	 * its decider, or HR for the Director's own; nobody for a type that needs no approval.
	 *
	 * @return RecursosHumanosRequest
	 */
	private function asked(string $viewer, Request $request, Unit $unit): array {
		$this->events->request(RequestSubmitted::class, $request);
		$uid = $request->getUid();
		$type = $this->typeOf($request);
		$person = $this->people->byUid($uid);
		if ($person !== null && $type === Absence::Notice) {
			$this->notices->informed($request, $this->accounts->name($uid), $this->deciders->of($person));
		} elseif ($person !== null && $type->needsApproval()) {
			$decider = $this->deciders->of($person);
			if ($decider->capacity === Capacity::External) {
				$this->notices->askedOutside($request, $unit, $this->accounts->name($uid), $this->access->hrOfficers());
			} else {
				$this->notices->asked($request, $unit, $this->accounts->name($uid), $decider);
			}
		}
		return $this->views($viewer, [$request])[0];
	}

	/**
	 * The written signature (CONTEXT.md), each part trimmed.
	 *
	 * @return array{string, string} the nombres and the apellidos
	 * @throws Refused a part blank or over the columns' length
	 */
	private static function writtenSignature(string $givenNames, string $surnames): array {
		$signature = [trim($givenNames), trim($surnames)];
		if (in_array('', $signature, true)) {
			throw new Refused(self::UNSIGNED);
		}
		if (max(array_map(mb_strlen(...), $signature)) > self::SIGNATURE_LENGTH) {
			throw new Refused(self::LONG_SIGNATURE);
		}
		return $signature;
	}

	/** @param array{string, string} $signature */
	private static function sign(Request $request, array $signature): void {
		$request->setGivenNames($signature[0]);
		$request->setSurnames($signature[1]);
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

	/**
	 * Each queued Request's teammates away on overlapping dates: the people who share its
	 * person's Jefatura, the person left out.
	 *
	 * @param list<Request> $queue
	 * @return list<array{request: int, absence: RecursosHumanosRequestLine}>
	 */
	private function awayDuring(string $viewer, array $queue): array {
		$away = [];
		foreach ($queue as $request) {
			$person = $this->people->byUid($request->getUid());
			if ($person?->getJefatura() === null) {
				continue;
			}
			foreach (array_filter($this->ofPeers($request, $person), self::away(...)) as $other) {
				$away[] = ['request' => $request->getId(), 'absence' => $this->line($viewer, $other)];
			}
		}
		return $away;
	}

	/** Whether the Request's person is away on its days: its state says so, and it is days of a Leave type, not an Accumulation. */
	private static function away(Request $request): bool {
		return $request->getKind() === RequestKind::Leave->value && RequestState::from($request->getState())->away();
	}

	/**
	 * @param array<Request> $requests
	 * @return list<Request> by first day, then oldest first
	 */
	private static function soonestFirst(array $requests): array {
		usort($requests, static fn (Request $a, Request $b): int => strcmp($a->getStartsOn(), $b->getStartsOn()) ?: $a->getId() <=> $b->getId());
		return $requests;
	}

	/**
	 * «También ausentes esos días»: the absences on the Request's days of the person's peers, the
	 * waiting ones marked by their state. A Sick leave reads «Ausente» whoever decides.
	 *
	 * @return list<RecursosHumanosRequestLine>
	 */
	private function overlap(Request $request, Person $person): array {
		if ($request->getKind() !== RequestKind::Leave->value) {
			return [];
		}
		$overlap = [];
		foreach ($this->ofPeers($request, $person) as $other) {
			$state = RequestState::from($other->getState());
			// An Absence notice counts once its Jefatura acknowledged it.
			if ($state === RequestState::Pending || ($state->away() && $state !== RequestState::Informed)) {
				// Read as nobody in particular, so a Sick leave stays «Ausente».
				$overlap[] = $this->line('', $other);
			}
		}
		return $overlap;
	}

	/**
	 * The peers' Requests for days within the Request's: the other people who share the person's
	 * Jefatura, or, for a person without one, the others without one.
	 *
	 * @return list<Request> soonest first
	 */
	private function ofPeers(Request $request, Person $person): array {
		$peers = [];
		foreach ($this->people->all() as $peer) {
			if ($peer->getUid() !== $person->getUid() && $peer->getJefatura() === $person->getJefatura()) {
				$peers[$peer->getUid()] = true;
			}
		}
		return self::soonestFirst(array_filter($this->requests->during($request->getStartsOn(), $request->getEndsOn()),
			static fn (Request $other): bool => isset($peers[$other->getUid()])));
	}

	/** @return RecursosHumanosRequestLine a Request as a line in «Mi equipo» or a list of absences, as $viewer reads it */
	private function line(string $viewer, Request $request): array {
		$type = $this->typeOf($request);
		$masked = $this->masked($viewer, $request, $type);
		return [
			'id' => $request->getId(),
			'person' => $this->accounts->view($request->getUid()),
			'leaveType' => $masked ? self::ABSENT : $type->id(),
			'leaveTypeTitle' => $masked ? Absence::ABSENT_TITLE : $type->title(),
			'from' => $request->getStartsOn(),
			'to' => $request->getEndsOn(),
			'unit' => $this->unitOf($request)->value,
			'measure' => $type->measure()->value,
			'days' => $request->getDays(),
			'state' => $request->getState(),
		];
	}

	/** Whether $viewer reads the Request as «Ausente»: a Sick leave, read by anyone but its person and HR. */
	private function masked(string $viewer, Request $request, LeaveType $type): bool {
		return $type === Absence::SickLeave && $viewer !== $request->getUid() && !$this->access->writes($viewer);
	}

	/** @throws DoesNotExistException no such Request, or not the viewer's to read */
	private function visible(string $viewer, int $id): Request {
		$request = $this->requests->byId($id);
		if ($request === null || !$this->reads($viewer, $request)) {
			throw new DoesNotExistException(self::NO_REQUEST);
		}
		return $request;
	}

	/**
	 * The Request, its row locked until the transaction ends, when the viewer reads it.
	 *
	 * @throws DoesNotExistException no such Request, or not the viewer's to read
	 */
	private function lockedVisible(string $viewer, int $id): Request {
		$request = $this->requests->lock($id);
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
		// The Jefatura reads their people's Requests also while someone else decides them.
		if ($person !== null && ($person->getJefatura() === $viewer || $this->deciders->of($person)->includes($viewer))) {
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
	 * @return list<RecursosHumanosRequest> as $viewer reads them
	 */
	private function views(string $viewer, array $requests): array {
		$trails = $this->steps->of(array_map(static fn (Request $request): int => $request->getId(), $requests));
		$ids = [];
		foreach ($trails as $trail) {
			foreach ($trail as $step) {
				$ids[] = $step->getDelegationId();
			}
		}
		$delegations = $this->deciders->delegations(array_values(array_unique(array_filter($ids, static fn (?int $id): bool => $id !== null))));
		$theirs = [];
		$people = [];
		$deciders = [];
		$views = [];
		foreach ($requests as $request) {
			$uid = $request->getUid();
			$theirs[$uid] ??= $this->requests->of($uid);
			if (!array_key_exists($uid, $people)) {
				$people[$uid] = $this->people->byUid($uid);
				$deciders[$uid] = $people[$uid] === null ? null : $this->deciders->of($people[$uid]);
			}
			$views[] = $this->view($viewer, $request, $trails[$request->getId()], $delegations, $theirs[$uid], $people[$uid], $deciders[$uid]);
		}
		return $views;
	}

	/**
	 * @param list<RequestStep> $trail
	 * @param array<int, Delegation> $delegations by id
	 * @param list<Request> $theirs the person's Requests
	 * @param Person|null $person their record, and who decides their Requests today
	 * @return RecursosHumanosRequest as $viewer reads it
	 */
	private function view(string $viewer, Request $request, array $trail, array $delegations, array $theirs, ?Person $person, ?Decider $decider): array {
		$uid = $request->getUid();
		$type = $this->typeOf($request);
		$state = RequestState::from($request->getState());
		$count = $this->count($request);
		$accumulation = $request->getKind() === RequestKind::Accumulation->value;
		$available = $state->inFlight() && !$accumulation && $type->keepsBalance() ? $this->available($uid, $type, $count['years'], $theirs, $request->getId()) : [];
		$user = $this->users->get($uid);
		$cited = [];
		foreach ($request->cited() as $rule) {
			$version = $this->rules->version($rule['rule'], $rule['version']);
			if ($version !== null) {
				$cited[] = RuleBook::view($version);
			}
		}
		$view = [
			'id' => $request->getId(),
			'person' => [
				'uid' => $uid,
				'name' => $this->accounts->name($uid),
				'cargos' => $user === null ? [] : $this->access->cargosOf($user),
				'shift' => $person?->getShift() === true,
			],
			'kind' => $request->getKind(),
			'leaveType' => $type->id(),
			'leaveTypeTitle' => $type->title(),
			'relationship' => $request->getRelationship(),
			'from' => $request->getStartsOn(),
			'to' => $request->getEndsOn(),
			'unit' => $this->unitOf($request)->value,
			'half' => $request->getHalf(),
			'measure' => $type->measure()->value,
			'days' => $request->getDays(),
			'adjustedDays' => $request->getAdjustedDays(),
			'years' => $count['years'],
			'counted' => $count['counted'],
			'skipped' => $count['skipped'],
			'state' => $state->value,
			'folio' => $request->getFolio(),
			'comment' => $request->getComment(),
			'writtenSignature' => $request->getGivenNames() === null ? null : ['givenNames' => $request->getGivenNames(), 'surnames' => (string)$request->getSurnames()],
			'enteredBy' => $request->getEnteredBy() === null ? null : $this->accounts->view((string)$request->getEnteredBy()),
			'late' => $request->getLate() === true,
			'cancellation' => $request->getCancellation(),
			'outsideDocument' => $request->getDocumentNumber() === null ? null : ['number' => $request->getDocumentNumber(), 'date' => (string)$request->getDocumentDate()],
			'decider' => ($state === RequestState::Pending || $state === RequestState::Informed || $request->getCancellation() === CancellationState::Asked->value) && $decider !== null
				? $this->deciders->view($decider) : null,
			'available' => $available,
			'warnings' => !$state->inFlight() ? [] : ($accumulation ? $this->oldestLapses($this->ledger->of($uid), Day::year($request->getEndsOn()))
				: $this->blockWarnings($type, $count['years'], $available, $theirs, $request->getId())),
			'ruleVersions' => $cited,
			'trail' => array_map(fn (RequestStep $step): array => $this->stepView($step, $delegations), $trail),
		];
		// Only the Request's decider reads who else is away; to anyone else the field is absent.
		if ($decider?->includes($viewer) === true) {
			$view['overlap'] = $this->overlap($request, $person);
		}
		// A Sick leave is «Ausente» and its dates to everyone but its person and HR.
		return $this->masked($viewer, $request, $type)
			? array_replace($view, ['leaveType' => self::ABSENT, 'leaveTypeTitle' => Absence::ABSENT_TITLE, 'enteredBy' => null, 'writtenSignature' => null, 'ruleVersions' => [], 'trail' => []])
			: $view;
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
			'standsInFor' => $step->getStandsInFor() === null ? null : $this->accounts->view((string)$step->getStandsInFor()),
			'delegation' => $delegation === null ? null : $this->deciders->delegationView($delegation),
			'note' => $step->getNote(),
			'days' => $step->getDays(),
		];
	}

	private function step(Request $request, StepKind $kind, string $actor, ?Decider $decider, ?int $delegation, ?string $note): RequestStep {
		$step = new RequestStep();
		$step->setRequestId($request->getId());
		$step->setKind($kind->value);
		$step->setActor($actor);
		$step->setCapacity($decider?->capacity->value);
		$step->setStandsInFor($decider?->standsInFor);
		$step->setDelegationId($delegation);
		$step->setAt($this->time->getTime());
		$step->setNote($note);
		return $step;
	}

	/** @throws Refused no Leave type has that API value */
	private function type(string $leaveType): LeaveType {
		return $this->rules->leaveType($leaveType) ?? throw new Refused(self::LEAVE_TYPE);
	}

	/** The Leave type of a Request; the app keeps every type it ever had. */
	private function typeOf(Request $request): LeaveType {
		return $this->rules->leaveType($request->getLeaveType()) ?? throw new LogicException('A Request of a Leave type the app does not know');
	}

	/**
	 * The hours an hour-based Leave type's Request takes; null for any other type.
	 *
	 * @throws Refused hours for a type in days, or none or out of range for one in hours
	 */
	private static function hours(LeaveType $type, ?float $hours): ?float {
		if ($type->measure() !== Measure::Hours) {
			return $hours === null ? null : throw new Refused(self::NOT_HOURS);
		}
		if ($hours === null || $hours < 0.5 || $hours > 24 || !Measure::inHalfSteps($hours)) {
			throw new Refused(self::HOURS);
		}
		return $hours;
	}

	/**
	 * A bereavement's relationship; null for any other Leave type.
	 *
	 * @throws Refused a bereavement without a known one, or another type with one
	 */
	private static function relationship(LeaveType $type, ?string $relationship): ?Relationship {
		if ($type !== LegalLeaveType::Bereavement) {
			return $relationship === null || $relationship === '' ? null : throw new Refused(self::NOT_BEREAVEMENT);
		}
		return Relationship::tryFrom((string)$relationship) ?? throw new Refused(self::RELATIONSHIP);
	}
}
