<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Controller;

use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\AppInfo\Application;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Ledger\RecountOffers;
use OCA\RecursosHumanos\People\People;
use OCA\RecursosHumanos\RecordSheet\InitialLoad;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\Requests\Deciders;
use OCA\RecursosHumanos\Requests\Requests;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\RuleBook\LocalLeaveTypes;
use OCA\RecursosHumanos\RuleBook\RuleBook;
use OCA\RecursosHumanos\Setup\Setup;
use OCA\RecursosHumanos\Statements\Statements;
use OCA\RecursosHumanos\WorkingDays\PublicHolidays;
use OCA\RecursosHumanos\WorkingDays\WorkingDays;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * «Recursos Humanos» over OCS: API v1, the one its own pages read and outside systems use
 * (recursos-humanos#1, API contract). v1 only grows; a change that would break callers ships as
 * v2 beside it. Consumers send `OCS-APIRequest: true`, which is also the CSRF protection, and get
 * the OCS envelope back; a session or a Nextcloud app password signs them in. Every route is
 * attribute-routed, open to any signed-in person and rate-limited (MetadataTest holds all three);
 * who may see what is checked inside each action, through Access. A refusal answers
 * aps-common's client error shape, `{message}`, with the Spanish reason the screens show.
 *
 * @psalm-import-type RecursosHumanosAccumulationPreview from ResponseDefinitions
 * @psalm-import-type RecursosHumanosDelegation from ResponseDefinitions
 * @psalm-import-type RecursosHumanosGroup from ResponseDefinitions
 * @psalm-import-type RecursosHumanosHoliday from ResponseDefinitions
 * @psalm-import-type RecursosHumanosHolidayRefresh from ResponseDefinitions
 * @psalm-import-type RecursosHumanosInitialLoadRow from ResponseDefinitions
 * @psalm-import-type RecursosHumanosLeaveType from ResponseDefinitions
 * @psalm-import-type RecursosHumanosLocalLeaveType from ResponseDefinitions
 * @psalm-import-type RecursosHumanosPerson from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRecountLine from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRecountOffer from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRecountOfferLine from ResponseDefinitions
 * @psalm-import-type RecursosHumanosPersonItem from ResponseDefinitions
 * @psalm-import-type RecursosHumanosPreview from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRequest from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRequestLine from ResponseDefinitions
 * @psalm-import-type RecursosHumanosRuleVersion from ResponseDefinitions
 * @psalm-import-type RecursosHumanosStaffEntry from ResponseDefinitions
 * @psalm-import-type RecursosHumanosTeamMember from ResponseDefinitions
 * @psalm-import-type RecursosHumanosTotal from ResponseDefinitions
 */
#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class ApiController extends OCSController {
	/** Reads: a ceiling against a runaway client, not a quota. */
	private const READ_LIMIT = 120;
	/** Writes: a ceiling against a runaway client. */
	private const WRITE_LIMIT = 30;
	private const PERIOD = 60;

	public function __construct(
		IRequest $request,
		private Access $access,
		private People $people,
		private WorkingDays $workingDays,
		private PublicHolidays $publicHolidays,
		private RuleBook $rules,
		private RecountOffers $recountOffers,
		private LocalLeaveTypes $localLeaveTypes,
		private Requests $requests,
		private Deciders $deciders,
		private InitialLoad $initialLoad,
		private Setup $setup,
		private Statements $statements,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Who the caller is to «Recursos Humanos»: their account, the roles their cargo groups, the
	 * Overview groups, Nextcloud's administrators and the person records give, and their own record
	 * with this year's Balances and Available days, Years of service, Movements and who decides
	 * their Requests («Mis días»)
	 *
	 * @return DataResponse<Http::STATUS_OK, array{uid: string, roles: array{hrOfficer: bool, director: bool, subdirector: bool, jefatura: bool, standIn: bool, overview: bool, administrator: bool}, person: ?RecursosHumanosPerson}, array{}>
	 *
	 * 200: The caller, their roles and their record, null until HR completes it
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/me')]
	public function me(): DataResponse {
		$uid = (string)$this->userId;
		return new DataResponse(['uid' => $uid, 'roles' => $this->access->rolesOf($uid), 'person' => $this->people->mine($uid)]);
	}

	/**
	 * «Personal»: every account with its person record and this year's Balances, Available days
	 * and Years of service, sorted by name, those without one marked incomplete («Falta
	 * completar»); anyone but an HR officer or an Overview group member gets only their own
	 *
	 * @return DataResponse<Http::STATUS_OK, array{people: list<RecursosHumanosStaffEntry>}, array{}>
	 *
	 * 200: The people the caller may see
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/people')]
	public function people(): DataResponse {
		return new DataResponse(['people' => $this->people->listFor((string)$this->userId)]);
	}

	/**
	 * «Mi equipo»: the people whose Jefatura is the caller, or a Jefatura the caller stands in for
	 * today, the caller left out, sorted by name, each with this year's Balances and Available
	 * days, their Requests waiting for a decision, oldest first, and their next absences, soonest
	 * first; a Sick leave reads «Ausente»
	 *
	 * @return DataResponse<Http::STATUS_OK, array{people: list<RecursosHumanosTeamMember>}, array{}>
	 *
	 * 200: The caller's team, empty when they lead nobody
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/team')]
	public function team(): DataResponse {
		return new DataResponse(['people' => $this->people->team((string)$this->userId)]);
	}

	/**
	 * One person's record, by account, with their Regime lines and the record's trail: the caller's
	 * own, their team's for a Jefatura or an active Stand-in («Mi equipo»), or anyone's for an HR
	 * officer
	 *
	 * @param string $uid The person's account id
	 * @return DataResponse<Http::STATUS_OK, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The record
	 * 404: The account has no record, or it is not the caller's to read
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/people/{uid}')]
	public function person(string $uid): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->one((string)$this->userId, $uid)]);
	}

	/**
	 * «Descargar cartola»: the Cartola de días of a person's year as a PDF, with each Leave type's
	 * Balance and Available days, the year's Movements and the day it is printed, for whoever reads
	 * their record
	 *
	 * @param string $uid The person's account id
	 * @param int|null $year From the start date's year to this year; this year when none is given
	 * @return DataDownloadResponse<Http::STATUS_OK, 'application/pdf', array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Cartola de días
	 * 404: The account has no record, or it is not the caller's to read
	 * 422: The year is before the start date's year or after this year
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/people/{uid}/cartola')]
	public function cartola(string $uid, ?int $year = null): DataDownloadResponse|DataResponse {
		try {
			[$bytes, $name] = $this->statements->cartola((string)$this->userId, $uid, $year);
			return new DataDownloadResponse($bytes, $name, 'application/pdf');
		} catch (DoesNotExistException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (Refused $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/**
	 * «Completar ficha»: an HR officer writes the record of an account that has none, with its first Regime line
	 *
	 * @param string $uid The account's uid
	 * @param string $startDate The start date, YYYY-MM-DD
	 * @param 'estatutoAps'|'honorarios' $regime The Regime
	 * @param string $regimeFrom The date the Regime applies from, YYYY-MM-DD
	 * @param int $priorMonths Prior public service, in months
	 * @param bool $shift Whether the person works shifts
	 * @param string|null $jefatura The Jefatura's uid; none sends the person's Requests to the Director
	 * @return DataResponse<Http::STATUS_CREATED, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The completed record
	 * 403: The caller is not an HR officer
	 * 404: No such account
	 * 422: A field is missing or wrong, the Regime starts after the start date, or the account already has its record
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/people')]
	public function completeRecord(string $uid, string $startDate, string $regime,
		string $regimeFrom, int $priorMonths = 0, bool $shift = false, ?string $jefatura = null): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->complete((string)$this->userId, $uid,
			$startDate, $regime, $regimeFrom, $priorMonths, $shift, $jefatura)], Http::STATUS_CREATED);
	}

	/**
	 * «Cambiar régimen»: a new dated Regime line with its reason; the earlier lines stay, and the
	 * Recount writes what it changes in the grants, without notifications
	 *
	 * @param string $uid The person's account id
	 * @param 'estatutoAps'|'honorarios' $regime The new Regime
	 * @param string $from The date it applies from, YYYY-MM-DD
	 * @param string $reason Why, for the record's trail
	 * @return DataResponse<Http::STATUS_CREATED, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The record with its new line and the Recount's Movements
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: A field is missing or wrong, the date is before the first line, the Regime is already the one in force then, a line already starts on that date, or the reason is missing or above 1000 characters
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/people/{uid}/regimes')]
	public function changeRegime(string $uid, string $regime, string $from, string $reason): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->changeRegime((string)$this->userId, $uid, $regime, $from, $reason)],
			Http::STATUS_CREATED);
	}

	/**
	 * The Recount a Regime change would write: each year's difference in the person's grants, by
	 * Leave type; nothing is written
	 *
	 * @param string $uid The person's account id
	 * @param 'estatutoAps'|'honorarios' $regime The new Regime
	 * @param string $from The date it applies from, YYYY-MM-DD
	 * @return DataResponse<Http::STATUS_OK, array{recount: list<RecursosHumanosRecountLine>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: Each year's differences, oldest year first; none when the change moves no grant
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: A field is missing or wrong, the date is before the first line, the Regime is already the one in force then, or a line already starts on that date
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/people/{uid}/regimes/recount')]
	public function regimeRecount(string $uid, string $regime, string $from): DataResponse {
		return $this->answer(fn (): array => ['recount' => $this->people->regimeRecount((string)$this->userId, $uid, $regime, $from)]);
	}

	/**
	 * «Corregir fecha de ingreso»: HR corrects the start date with a reason the record's trail
	 * keeps, and the Recount writes what it changes in the grants, without notifications
	 *
	 * @param string $uid The person's account id
	 * @param string $startDate The corrected start date, YYYY-MM-DD
	 * @param string $reason Why, for the record's trail and the Recount's Movements
	 * @return DataResponse<Http::STATUS_OK, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The record with its start date and the Recount's Movements
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: The date is no day or the start date the record has, or the reason is missing or above 1000 characters
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/people/{uid}/start-date')]
	public function correctStartDate(string $uid, string $startDate, string $reason): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->correctStartDate((string)$this->userId, $uid, $startDate, $reason)]);
	}

	/**
	 * The Recount a start date correction would write: each year's difference in the person's
	 * grants, by Leave type; nothing is written
	 *
	 * @param string $uid The person's account id
	 * @param string $startDate The corrected start date, YYYY-MM-DD
	 * @return DataResponse<Http::STATUS_OK, array{recount: list<RecursosHumanosRecountLine>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: Each year's differences, oldest year first; none when the correction moves no grant
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: The date is no day or the start date the record has
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/people/{uid}/start-date/recount')]
	public function startDateRecount(string $uid, string $startDate): DataResponse {
		return $this->answer(fn (): array => ['recount' => $this->people->startDateRecount((string)$this->userId, $uid, $startDate)]);
	}

	/**
	 * «Corregir servicio anterior»: HR corrects the prior public service with a reason the record's
	 * trail keeps, and the Recount writes what it changes in the grants, without notifications
	 *
	 * @param string $uid The person's account id
	 * @param float $priorMonths The corrected prior public service, a whole number of months from 0
	 * @param string $reason Why, for the record's trail and the Recount's Movements
	 * @return DataResponse<Http::STATUS_OK, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The record with its prior public service and the Recount's Movements
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: The months are not a whole number from 0 to 1200 or are those the record has, or the reason is missing or above 1000 characters
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/people/{uid}/prior-service')]
	public function correctPriorService(string $uid, float $priorMonths, string $reason): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->correctPriorService((string)$this->userId, $uid, $priorMonths, $reason)]);
	}

	/**
	 * The Recount a prior public service correction would write: each year's difference in the
	 * person's grants, by Leave type; nothing is written
	 *
	 * @param string $uid The person's account id
	 * @param float $priorMonths The corrected prior public service, a whole number of months from 0
	 * @return DataResponse<Http::STATUS_OK, array{recount: list<RecursosHumanosRecountLine>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: Each year's differences, oldest year first; none when the correction moves no grant
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: The months are not a whole number from 0 to 1200 or are those the record has
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/people/{uid}/prior-service/recount')]
	public function priorServiceRecount(string $uid, float $priorMonths): DataResponse {
		return $this->answer(fn (): array => ['recount' => $this->people->priorServiceRecount((string)$this->userId, $uid, $priorMonths)]);
	}

	/**
	 * «Corregir saldo»: HR adds or takes days or hours of one Leave type in one period with a
	 * reason, as a correction Movement, without notifications; one for a Closed year is written in
	 * the current year as «Corrección de <año>»
	 *
	 * @param string $uid The person's account id
	 * @param string $leaveType The Leave type, one with a Balance
	 * @param int $period The period's year, from the start date's to the current year
	 * @param float $days The days, or hours, added (positive) or taken (negative), in whole or half steps, at most a year's
	 * @param string $reason Why, for the person's Movements
	 * @return DataResponse<Http::STATUS_CREATED, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The record with the correction among its Movements
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: No Leave type with a Balance, a period outside the person's years, days or hours out of range, or the reason is missing or above 1000 characters
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/people/{uid}/corrections')]
	public function correctBalance(string $uid, string $leaveType, int $period, float $days, string $reason): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->correctBalance((string)$this->userId, $uid, $leaveType, $period, $days, $reason)],
			Http::STATUS_CREATED);
	}

	/**
	 * «Completar ficha» for a mid-year joiner: an HR officer sets this year's Administrative days,
	 * which the establishment rule leaves to HR
	 *
	 * @param string $uid The person's account id
	 * @param float $days From 0 to the year's Administrative days, in whole or half days
	 * @return DataResponse<Http::STATUS_CREATED, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The record with its Administrative days granted
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: The person is not a mid-year joiner whose days HR sets, they are already set, or the number is out of range
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/people/{uid}/administrative-days')]
	public function setAdministrativeDays(string $uid, float $days): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->setAdministrativeDays((string)$this->userId, $uid, $days)],
			Http::STATUS_CREATED);
	}

	/**
	 * «Asignar jefatura»: an HR officer assigns or changes the person's Jefatura, or leaves them
	 * without one; their pending Requests go to the new decider
	 *
	 * @param string $uid The person's account id
	 * @param string $jefatura The Jefatura's account (uid); empty for none
	 * @return DataResponse<Http::STATUS_CREATED, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The record with its Jefatura
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: The Jefatura is the person, or no account
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/people/{uid}/jefatura')]
	public function assignJefatura(string $uid, string $jefatura): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->assignJefatura((string)$this->userId, $uid, $jefatura)], Http::STATUS_CREATED);
	}

	/**
	 * «Cambiar turno»: an HR officer sets whether the person works shifts
	 *
	 * @param string $uid The person's account id
	 * @param bool $shift Whether the person works shifts
	 * @return DataResponse<Http::STATUS_CREATED, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 201: The record with its shift
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/people/{uid}/shift')]
	public function changeShift(string $uid, bool $shift): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->changeShift((string)$this->userId, $uid, $shift)], Http::STATUS_CREATED);
	}

	/**
	 * «Nombrar subrogante»: an HR officer names who decides the Requests of a Jefatura's people in
	 * their place from one day to another; the Stand-in is notified
	 *
	 * @param string $uid The Jefatura's account id
	 * @param string $standIn The Stand-in's account (uid)
	 * @param string $from The first day, YYYY-MM-DD
	 * @param string $to The last day, YYYY-MM-DD
	 * @return DataResponse<Http::STATUS_CREATED, array{person: RecursosHumanosPerson}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Jefatura's record with its Stand-ins
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: The person is the Director or nobody's Jefatura, the Stand-in is missing, no account or the Jefatura, or the range is not two days in order
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/people/{uid}/stand-ins')]
	public function nameStandIn(string $uid, string $standIn, string $from, string $to): DataResponse {
		return $this->answer(fn (): array => ['person' => $this->people->nameStandIn((string)$this->userId, $uid, $standIn, $from, $to)], Http::STATUS_CREATED);
	}

	/**
	 * Normativa: every Rule version the app applies, with its value, legal basis and the day it takes effect
	 *
	 * @return DataResponse<Http::STATUS_OK, array{rules: list<RecursosHumanosRuleVersion>}, array{}>
	 *
	 * 200: The Rule versions, by title
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/rules')]
	public function rules(): DataResponse {
		return new DataResponse(['rules' => $this->rules->all()]);
	}

	/**
	 * «Ajustes › Normativa»: each Recount offer, newest first; the open one, which HR confirms or
	 * dismisses, and those settled, with who settled them and why
	 *
	 * @return DataResponse<Http::STATUS_OK, array{offers: list<RecursosHumanosRecountOffer>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The Recount offers, newest first
	 * 403: The caller is not an HR officer
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/recount-offers')]
	public function recountOffers(): DataResponse {
		return $this->answer(fn (): array => ['offers' => $this->recountOffers->all((string)$this->userId)]);
	}

	/**
	 * The open Recount offer's Recount, from its earliest date and by the Rule book as it reads now: each
	 * difference of the grants and the Registered Requests dated on or after it, outside the Closed
	 * years, by person, year and Leave type; nothing is written
	 *
	 * @param int $id The Recount offer's id
	 * @return DataResponse<Http::STATUS_OK, array{recount: list<RecursosHumanosRecountOfferLine>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The differences, by person name, then year, then Leave type
	 * 403: The caller is not an HR officer
	 * 404: No such Recount offer
	 * 422: The Recount offer is already confirmed or dismissed
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/recount-offers/{id}/recount', requirements: ['id' => '\d+'])]
	public function recountOfferRecount(int $id): DataResponse {
		return $this->answer(fn (): array => ['recount' => $this->recountOffers->preview((string)$this->userId, $id)]);
	}

	/**
	 * «Confirmar recálculo»: an HR officer confirms the open Recount offer, and each difference its
	 * Recount shows is written as a correction Movement with the reason, without notifications
	 *
	 * @param int $id The Recount offer's id
	 * @param string $reason Why, for the history and the Movements, up to 1000 characters
	 * @return DataResponse<Http::STATUS_OK, array{offer: RecursosHumanosRecountOffer}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Recount offer, confirmed
	 * 403: The caller is not an HR officer
	 * 404: No such Recount offer
	 * 422: The Recount offer is already confirmed or dismissed, or the reason is missing or too long
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/recount-offers/{id}/confirmation', requirements: ['id' => '\d+'])]
	public function confirmRecountOffer(int $id, string $reason): DataResponse {
		return $this->answer(fn (): array => ['offer' => $this->recountOffers->confirm((string)$this->userId, $id, $reason)]);
	}

	/**
	 * «Descartar recálculo»: an HR officer dismisses the open Recount offer with the reason, and
	 * nothing is written
	 *
	 * @param int $id The Recount offer's id
	 * @param string $reason Why, for the history, up to 1000 characters
	 * @return DataResponse<Http::STATUS_OK, array{offer: RecursosHumanosRecountOffer}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Recount offer, dismissed
	 * 403: The caller is not an HR officer
	 * 404: No such Recount offer
	 * 422: The Recount offer is already confirmed or dismissed, or the reason is missing or too long
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/recount-offers/{id}/dismissal', requirements: ['id' => '\d+'])]
	public function dismissRecountOffer(int $id, string $reason): DataResponse {
		return $this->answer(fn (): array => ['offer' => $this->recountOffers->dismiss((string)$this->userId, $id, $reason)]);
	}

	/**
	 * The Public holidays of a year, by date: the national list the app ships, the late additions
	 * the holiday refresh read from the online list, and the regional and local days HR added,
	 * each with its scope and source; and when the holiday refresh last read the online list and
	 * whether it failed since
	 *
	 * @param int $year The year
	 * @return DataResponse<Http::STATUS_OK, array{holidays: list<RecursosHumanosHoliday>, refresh: RecursosHumanosHolidayRefresh}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The year's holidays; `id` is set on the days the list gained after the release
	 * 404: The app has no list for that year yet
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/holidays')]
	public function holidays(int $year): DataResponse {
		return $this->answer(fn (): array => ['holidays' => $this->workingDays->holidays($year), 'refresh' => $this->publicHolidays->state()]);
	}

	/**
	 * «Agregar día feriado»: an HR officer adds a regional or local Public holiday, and each Request
	 * that covers the day is recounted at once: its days follow, a Registered one gets the day back
	 * by a holiday return Movement, and the person and HR are notified
	 *
	 * @param string $date The day, YYYY-MM-DD, of a year the app has a list for
	 * @param string $name Its name, up to 100 characters
	 * @param 'regional'|'local' $scope Where it is a holiday; the national days come with the app and the holiday refresh
	 * @return DataResponse<Http::STATUS_CREATED, array{holiday: RecursosHumanosHoliday, recounted: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The holiday added, and how many Requests were recounted
	 * 403: The caller is not an HR officer
	 * 422: The day, the name or the scope is missing or wrong, the year has no list, or the day already is a holiday
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/holidays')]
	public function addHoliday(string $date, string $name, string $scope): DataResponse {
		return $this->answer(fn (): array => $this->publicHolidays->add((string)$this->userId, $date, $name, $scope), Http::STATUS_CREATED);
	}

	/**
	 * «Quitar»: an HR officer removes a regional or local Public holiday HR added, and each Request
	 * that covers the day is recounted at once, as when one is added
	 *
	 * @param int $id The holiday's id, from the year's list
	 * @return DataResponse<Http::STATUS_OK, array{recounted: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: How many Requests were recounted
	 * 403: The caller is not an HR officer
	 * 404: No such holiday in the list
	 * 422: The holiday is a national one
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/holidays/{id}/removal', requirements: ['id' => '\d+'])]
	public function removeHoliday(int $id): DataResponse {
		return $this->answer(fn (): array => $this->publicHolidays->remove((string)$this->userId, $id));
	}

	/**
	 * A Request's count before it is sent, as «Nueva solicitud» shows it while the dates change: the
	 * days counted, the days skipped with their reason and holiday name, and the days per year.
	 * With a Leave type it counts in that type's unit, up to the last day a fixed-length type
	 * reaches, a half day as 0,5, and adds, for the caller or the person they enter it for, what a
	 * send would refuse on, its warnings (the 10-day block of Annual leave among them) and Available
	 * in each year of the range, a later year with what its Year close will grant; it writes nothing
	 *
	 * @param string $from The first day, YYYY-MM-DD
	 * @param string $to The last day, YYYY-MM-DD, counted too; a fixed-length Leave type (marriage, bereavement, birth) finds its own, and refuses another
	 * @param 'habiles'|'corridos'|null $unit días hábiles skip Saturdays, Sundays and Public holidays; días corridos count every day. Required without a Leave type; with one, it must be that type's
	 * @param string|null $leaveType The Leave type asked for, which sets the unit: a Legal leave type's value, or a Local leave type's `local-` id
	 * @param 'child'|'spouse'|'childInGestation'|'parentOrSibling'|null $relationship Who died, required for a bereavement and refused for any other type
	 * @param string|null $uid The account of the person an HR officer or their Jefatura enters the Request for; none is the caller
	 * @param float|null $hours The hours an hour-based Leave type takes on its one day, from 0.5 to 24 in half hours; required for one and refused for any other type
	 * @param 'morning'|'afternoon'|null $half A half day, the morning or the afternoon of the one day of a Leave type taken by halves (as its Balance's `halves` says); none: whole days
	 * @return DataResponse<Http::STATUS_OK, RecursosHumanosPreview, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The count, its last day and its unit, with the reasons a send would be refused (none: it may be sent) and the warnings, which never refuse
	 * 404: The account is nobody the caller may enter a Request for
	 * 422: A date, the unit, the Leave type, the relationship, the hours or the half day is missing or wrong, the unit is not the Leave type's, a half day has no Leave type, one taken by halves or one day, the last day is not a fixed-length type's own nor an hour-based type's first, the range ends before it starts, or, in días hábiles, the app has no Public holiday list for one of its years
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/requests/preview')]
	public function previewRequest(string $from, string $to = '', ?string $unit = null, ?string $leaveType = null, ?string $relationship = null, ?string $uid = null, ?float $hours = null, ?string $half = null): DataResponse {
		return $this->answer(fn (): array => $this->requests->preview((string)$this->userId, $from, $to, $unit, $leaveType, $relationship, $uid, $hours, $half));
	}

	/**
	 * «Nueva solicitud»'s type picker: every Legal leave type, then every Local leave type, whether
	 * it keeps a Balance, its unit, its measure, whether it needs approval and, for a fixed-length
	 * one, its days, by the Rule versions in force today; a bereavement's per relationship
	 *
	 * @return DataResponse<Http::STATUS_OK, array{leaveTypes: list<RecursosHumanosLeaveType>}, array{}>
	 *
	 * 200: The Leave types
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/leave-types')]
	public function leaveTypes(): DataResponse {
		return new DataResponse(['leaveTypes' => $this->requests->leaveTypes()]);
	}

	/**
	 * «En nombre de»: the people the caller may enter a Request for, by name: everyone with a
	 * record for an HR officer, a Jefatura's own people, and nobody for anyone else
	 *
	 * @return DataResponse<Http::STATUS_OK, array{people: list<array{uid: string, name: string}>}, array{}>
	 *
	 * 200: The people, maybe none
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/requests/on-behalf')]
	public function onBehalf(): DataResponse {
		return new DataResponse(['people' => $this->requests->onBehalf((string)$this->userId)]);
	}

	/**
	 * «Pedir acumulación del feriado legal» before it is sent: the days of this year's Annual leave
	 * left after the caller's Requests in flight, the unit they count in, and what a send would
	 * refuse on; it writes nothing
	 *
	 * @return DataResponse<Http::STATUS_OK, RecursosHumanosAccumulationPreview, array{}>
	 *
	 * 200: The year, its days and their unit, with the reasons a send would be refused (none: it may be sent)
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/requests/accumulation/preview')]
	public function previewAccumulation(): DataResponse {
		return new DataResponse($this->requests->previewAccumulation((string)$this->userId));
	}

	/**
	 * «Pedir acumulación del feriado legal»: the caller asks to carry this year's unused Annual
	 * leave into the next year; the Request waits for its decider, who is notified, and is decided
	 * and registered like any other, taking no days. It is refused when the caller may not ask for
	 * Annual leave today, nobody can decide it, no day of this year's is left, or this year's
	 * Accumulation is already in flight or registered
	 *
	 * @param string $givenNames The written signature's nombres, those of the person the Request is for, up to 200 characters
	 * @param string $surnames The written signature's apellidos, up to 200 characters
	 * @param string $comment For the decider, up to 1000 characters; empty for none
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The pending Accumulation
	 * 422: The written signature is blank or too long, the comment is too long, or a check refuses it, with every reason
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/accumulation')]
	public function askAccumulation(string $givenNames, string $surnames, string $comment): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->askAccumulation((string)$this->userId, $givenNames, $surnames, $comment)], Http::STATUS_CREATED);
	}

	/**
	 * «Mis solicitudes»: the caller's own Requests, newest first, each with its trail and the Rule
	 * versions it was counted with
	 *
	 * @return DataResponse<Http::STATUS_OK, array{requests: list<RecursosHumanosRequest>}, array{}>
	 *
	 * 200: The caller's Requests
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/requests')]
	public function myRequests(): DataResponse {
		return new DataResponse(['requests' => $this->requests->mine((string)$this->userId)]);
	}

	/**
	 * «Nueva solicitud»: the caller asks for days of a Leave type, whole or a half day, or enters
	 * them for a person as an HR officer or that person's Jefatura; the Request is the person's and
	 * waits for its decider, who is notified; a person on honorarios informs an Absence notice,
	 * which waits for that decider to acknowledge it. A first day already past is allowed and
	 * marked «Ingresada después». It is refused when the person's record is incomplete, it is a
	 * Sick leave, which HR records, an Absence notice under the Estatuto APS or any other Leave type
	 * on honorarios, Annual leave has not started for them, nobody can decide it, it counts no day,
	 * it overlaps another Request in flight, it is above Available in one of its years, or unpaid
	 * leave goes above the year's days; a warning, such as the 10-day block, never refuses it
	 *
	 * @param string $leaveType The Leave type: a Legal leave type's value, a Local leave type's `local-` id, or `absenceNotice`
	 * @param string $from The first day, YYYY-MM-DD
	 * @param string $to The last day, YYYY-MM-DD, counted too; a fixed-length Leave type (marriage, bereavement, birth) finds its own, and refuses another
	 * @param string $givenNames The written signature's nombres, those of the person the Request is for, up to 200 characters
	 * @param string $surnames The written signature's apellidos, up to 200 characters
	 * @param string $comment For the decider, up to 1000 characters
	 * @param 'child'|'spouse'|'childInGestation'|'parentOrSibling'|null $relationship Who died, required for a bereavement and refused for any other type
	 * @param string|null $uid The account of the person an HR officer or their Jefatura enters the Request for; none is the caller
	 * @param float|null $hours The hours an hour-based Leave type takes on its one day, from 0.5 to 24 in half hours; required for one and refused for any other type
	 * @param 'morning'|'afternoon'|null $half A half day, the morning or the afternoon of the one day of a Leave type taken by halves (as its Balance's `halves` says); none: whole days
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The pending Request, the approved one of a Leave type that needs no approval, or the informed Absence notice
	 * 404: The account is nobody the caller may enter a Request for
	 * 422: A field is missing or wrong, or a check refuses it, with every reason
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests')]
	public function askRequest(string $leaveType, string $from, string $givenNames, string $surnames, string $to = '', string $comment = '', ?string $relationship = null, ?string $uid = null, ?float $hours = null, ?string $half = null): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->ask((string)$this->userId, $leaveType, $from, $to, $givenNames, $surnames, $comment, $relationship, $uid, $hours, $half)],
			Http::STATUS_CREATED);
	}

	/**
	 * One Request with its trail and the Rule versions it was counted with: for the person, its
	 * decider, whoever acted on it, and HR officers
	 *
	 * @param int $id The Request's id
	 * @return DataResponse<Http::STATUS_OK, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The Request
	 * 404: No such Request, or it is not the caller's to read
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/requests/{id}', requirements: ['id' => '\d+'])]
	public function request(int $id): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->one((string)$this->userId, $id)]);
	}

	/**
	 * «Comprobante»: the Receipt PDF of a Registered Request, with its trail, the Delegation and the
	 * lines for the signatures, for whoever reads the Request
	 *
	 * @param int $id The Request's id
	 * @return DataDownloadResponse<Http::STATUS_OK, 'application/pdf', array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The Receipt, «Comprobante folio N.pdf»
	 * 404: No such Request, it is not the caller's to read, or it has no Receipt
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/requests/{id}/receipt', requirements: ['id' => '\d+'])]
	public function requestReceipt(int $id): DataDownloadResponse|DataResponse {
		try {
			[$bytes, $name] = $this->requests->receipt((string)$this->userId, $id);
			return new DataDownloadResponse($bytes, $name, 'application/pdf');
		} catch (DoesNotExistException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * «Por decidir»: the pending Requests, the Absence notices to acknowledge and the asked
	 * Cancellations the caller decides, oldest first, each with Available before it, the
	 * Delegation in force, and each card's teammates away on overlapping dates, soonest first: the
	 * people who share its person's Jefatura with an approved or Registered Request or an informed
	 * or acknowledged Absence notice then, a Sick leave as «Ausente»
	 *
	 * @return DataResponse<Http::STATUS_OK, array{requests: list<RecursosHumanosRequest>, delegation: ?RecursosHumanosDelegation, away: list<array{request: int, absence: RecursosHumanosRequestLine}>}, array{}>
	 *
	 * 200: The caller's queue, empty when they decide nobody's Requests
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/decisions')]
	public function decisions(): DataResponse {
		return new DataResponse($this->requests->toDecide((string)$this->userId));
	}

	/**
	 * «Aprobar»: the decider approves a pending Request, recorded in their capacity and, for a
	 * Jefatura, by the Delegation in force; it then waits for HR to register it, and the person is
	 * notified
	 *
	 * @param int $id The Request's id
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The approved Request
	 * 403: The caller may read it but does not decide it
	 * 404: No such Request, or it is not the caller's to read
	 * 422: It is already decided, or it asks more than Available in a year
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/approval', requirements: ['id' => '\d+'])]
	public function approveRequest(int $id): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->approve((string)$this->userId, $id)], Http::STATUS_CREATED);
	}

	/**
	 * «Rechazar»: the decider rejects a pending Request, always with a written reason the person
	 * reads; Annual leave too, by the establishment rule that allows it, which the Request then
	 * cites
	 *
	 * @param int $id The Request's id
	 * @param string $reason Why, up to 1000 characters
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The rejected Request
	 * 403: The caller may read it but does not decide it
	 * 404: No such Request, or it is not the caller's to read
	 * 422: The reason is missing or too long, it is already decided, or the Rule version in force forbids rejecting Annual leave
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/rejection', requirements: ['id' => '\d+'])]
	public function rejectRequest(int $id, string $reason): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->reject((string)$this->userId, $id, $reason)], Http::STATUS_CREATED);
	}

	/**
	 * «Tomar conocimiento»: the caller acknowledges an Absence notice they decide; it leaves their
	 * «Por decidir»
	 *
	 * @param int $id The Request's id
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The acknowledged Absence notice
	 * 403: The caller does not decide the person's Requests
	 * 404: No such Request, or it is not the caller's to read
	 * 422: It is no Absence notice waiting to be acknowledged
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/acknowledgement', requirements: ['id' => '\d+'])]
	public function acknowledgeRequest(int $id): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->acknowledge((string)$this->userId, $id)], Http::STATUS_CREATED);
	}

	/**
	 * «Registrar licencia médica»: an HR officer records a person's Sick leave by its dates alone,
	 * with no diagnosis and no document; it is Registered at once and writes no Movement, and
	 * over a Registered Annual leave it gives no day back, which its trail says by the
	 * establishment rule it cites. Everyone but the person and HR reads it as «Ausente»
	 *
	 * @param string $uid The person's account id
	 * @param string $from The first day, YYYY-MM-DD
	 * @param string $to The last day, YYYY-MM-DD, counted too
	 * @param string $givenNames The written signature's nombres, those of the person, written by the HR officer, up to 200 characters
	 * @param string $surnames The written signature's apellidos, up to 200 characters
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Registered Sick leave
	 * 403: The caller is not an HR officer
	 * 404: The account has no record
	 * 422: A date is missing or wrong, the last day comes before the first, or the written signature is blank or too long
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/sick-leaves')]
	public function recordSickLeave(string $uid, string $from, string $to, string $givenNames, string $surnames): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->recordSickLeave((string)$this->userId, $uid, $from, $to, $givenNames, $surnames)], Http::STATUS_CREATED);
	}

	/**
	 * «Por registrar»: the approved Requests, the Director's pending ones waiting for their outside
	 * document and the confirmed Cancellations, oldest first, each with the Balance and Available
	 * before it, for HR to register
	 *
	 * @return DataResponse<Http::STATUS_OK, array{requests: list<RecursosHumanosRequest>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The queue, empty when nothing waits for registration
	 * 403: The caller is not an HR officer
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/registrations')]
	public function registrations(): DataResponse {
		return $this->answer(fn (): array => ['requests' => $this->requests->toRegister((string)$this->userId)]);
	}

	/**
	 * «Registrar»: an HR officer registers an approved Request; it takes the next Receipt folio,
	 * one use Movement per year it touches takes its days off the Balance, and the person is
	 * notified
	 *
	 * @param int $id The Request's id
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Registered Request
	 * 403: The caller is not an HR officer
	 * 404: No such Request
	 * 422: It is not approved, it is already registered, its Cancellation is confirmed, or it is the Director's, which takes the outside document
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/registration', requirements: ['id' => '\d+'])]
	public function registerRequest(int $id): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->register((string)$this->userId, $id)], Http::STATUS_CREATED);
	}

	/**
	 * «Registrar» a Director's Request: an HR officer registers the Director's pending Request,
	 * decided outside the app, with the outside document's number and date; it takes the next
	 * Receipt folio, and one use Movement per year it touches takes its days off the Balance
	 *
	 * @param int $id The Request's id
	 * @param string $documentNumber The outside document's number, up to 64 characters
	 * @param string $documentDate The outside document's date, YYYY-MM-DD, up to today
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Registered Request with its outside document
	 * 403: The caller is not an HR officer
	 * 404: No such Request
	 * 422: It is not the Director's pending Request, it is already registered, or the number or the date is missing or wrong
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/outside-registration', requirements: ['id' => '\d+'])]
	public function registerOutsideRequest(int $id, string $documentNumber, string $documentDate): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->registerOutside((string)$this->userId, $id, $documentNumber, $documentDate)],
			Http::STATUS_CREATED);
	}

	/**
	 * «Ajustar días»: an HR officer changes the days counted for a shift person's approved Request
	 * before registering it, with a reason the trail keeps beside the app's count; the Request
	 * cites the establishment rule that allows it
	 *
	 * @param int $id The Request's id
	 * @param float $days The days it takes, from 0.5 to the calendar days of its range, in half days
	 * @param string $reason Why, up to 1000 characters
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Request with its adjusted days
	 * 403: The caller is not an HR officer
	 * 404: No such Request
	 * 422: It is not approved or already registered, the person is not shift staff, it crosses 31 December, the Rule version in force forbids it, the reason is missing or too long, the days are out of range, or they are above Available
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/adjustment', requirements: ['id' => '\d+'])]
	public function adjustRequest(int $id, float $days, string $reason): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->adjust((string)$this->userId, $id, $days, $reason)], Http::STATUS_CREATED);
	}

	/**
	 * «Desistir»: the person withdraws their Request before anyone decides it; it leaves no
	 * Movement, and the decider is notified
	 *
	 * @param int $id The Request's id
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The withdrawn Request
	 * 403: The caller may read it but it is someone else's
	 * 404: No such Request, or it is not the caller's to read
	 * 422: It is already decided
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/withdrawal', requirements: ['id' => '\d+'])]
	public function withdrawRequest(int $id): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->withdraw((string)$this->userId, $id)], Http::STATUS_CREATED);
	}

	/**
	 * «Pedir anulación»: the person asks for the Cancellation of their approved or Registered
	 * Request before its first day; the decider is notified and confirms it or not
	 *
	 * @param int $id The Request's id
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Request with its Cancellation asked
	 * 403: The caller may read it but it is someone else's
	 * 404: No such Request, or it is not the caller's to read
	 * 422: It is a Sick leave, it is neither approved nor Registered, a Cancellation is already asked or confirmed, or its dates have started
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/cancellation', requirements: ['id' => '\d+'])]
	public function askCancellation(int $id): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->askCancellation((string)$this->userId, $id)], Http::STATUS_CREATED);
	}

	/**
	 * «Confirmar anulación»: the decider confirms the asked Cancellation, recorded in their
	 * capacity and, for a Jefatura, by the Delegation in force; it then waits for HR to register it
	 *
	 * @param int $id The Request's id
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Request with its Cancellation confirmed
	 * 403: The caller may read it but does not decide it
	 * 404: No such Request, or it is not the caller's to read
	 * 422: No Cancellation is asked
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/cancellation/confirmation', requirements: ['id' => '\d+'])]
	public function confirmCancellation(int $id): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->confirmCancellation((string)$this->userId, $id)], Http::STATUS_CREATED);
	}

	/**
	 * «No confirmar»: the decider does not confirm the asked Cancellation, always with a written
	 * reason the person reads; the Request stays as it was, and the person is notified
	 *
	 * @param int $id The Request's id
	 * @param string $reason Why, up to 1000 characters
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Request with its Cancellation not confirmed
	 * 403: The caller may read it but does not decide it
	 * 404: No such Request, or it is not the caller's to read
	 * 422: No Cancellation is asked, or the reason is missing or too long
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/cancellation/non-confirmation', requirements: ['id' => '\d+'])]
	public function notConfirmCancellation(int $id, string $reason): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->notConfirmCancellation((string)$this->userId, $id, $reason)], Http::STATUS_CREATED);
	}

	/**
	 * «Registrar anulación»: an HR officer registers a confirmed Cancellation; the Request is
	 * cancelled and, when it was Registered, one cancellation Movement per use Movement gives its
	 * days back; the person is notified
	 *
	 * @param int $id The Request's id
	 * @return DataResponse<Http::STATUS_CREATED, array{request: RecursosHumanosRequest}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The cancelled Request
	 * 403: The caller is not an HR officer
	 * 404: No such Request
	 * 422: Its Cancellation is not confirmed, or it is already registered
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/requests/{id}/cancellation/registration', requirements: ['id' => '\d+'])]
	public function registerCancellation(int $id): DataResponse {
		return $this->answer(fn (): array => ['request' => $this->requests->registerCancellation((string)$this->userId, $id)], Http::STATUS_CREATED);
	}

	/**
	 * «Ajustes › Puesta en marcha»: what still stops people from asking, one Spanish line per gap,
	 * each saying who fixes it; a fixed gap has no line
	 *
	 * @return DataResponse<Http::STATUS_OK, array{lines: list<string>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The lines, empty once nothing is missing
	 * 403: The caller is neither an HR officer nor an administrator
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/settings/setup')]
	public function setup(): DataResponse {
		return $this->answer(fn (): array => ['lines' => $this->setup->lines((string)$this->userId)]);
	}

	/**
	 * «Ajustes › Delegación»: the Director's Delegation in force, which lets the Jefaturas decide
	 * on the Director's behalf
	 *
	 * @return DataResponse<Http::STATUS_OK, array{delegation: ?RecursosHumanosDelegation}, array{}>
	 *
	 * 200: The Delegation in force, null until HR records one
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/settings/delegation')]
	public function delegation(): DataResponse {
		$delegation = $this->deciders->delegation();
		return new DataResponse(['delegation' => $delegation === null ? null : $this->deciders->delegationView($delegation)]);
	}

	/**
	 * «Guardar delegación»: an HR officer records the Delegation in force by its resolution's number
	 * and date; the earlier ones stay, and the decisions taken by them keep citing them
	 *
	 * @param string $number The resolution's number, up to 64 characters
	 * @param string $date The resolution's date, YYYY-MM-DD, up to today
	 * @return DataResponse<Http::STATUS_CREATED, array{delegation: RecursosHumanosDelegation}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Delegation now in force
	 * 403: The caller is not an HR officer
	 * 422: The number is missing or too long, or the date is not a day up to today
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/settings/delegation')]
	public function recordDelegation(string $number, string $date): DataResponse {
		return $this->answer(fn (): array => ['delegation' => $this->deciders->delegationView($this->deciders->record((string)$this->userId, $number, $date))],
			Http::STATUS_CREATED);
	}

	/**
	 * «Ajustes › Permisos locales»: every Local leave type, its terms, its days or hours per year
	 * in force today and its dated versions
	 *
	 * @return DataResponse<Http::STATUS_OK, array{localLeaveTypes: list<RecursosHumanosLocalLeaveType>}, array{}>
	 *
	 * 200: The Local leave types, oldest first
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/local-leave-types')]
	public function localLeaveTypes(): DataResponse {
		return new DataResponse(['localLeaveTypes' => $this->localLeaveTypes->all()]);
	}

	/**
	 * «Agregar permiso local»: an HR officer adds a Local leave type, in force from today; the
	 * staff under the Estatuto APS get this year's days or hours by a grant Movement at once
	 *
	 * @param string $name How a person reads it, up to 100 characters, unlike any other Leave type's
	 * @param 'days'|'hours' $measure Whether it counts days or hours
	 * @param 'habiles'|'corridos' $unit The days it may take: días hábiles or días corridos
	 * @param float $perYear Its days per year, from 0.5 to 366 in half days, or its hours, from 0.5 to 8784 in half hours
	 * @param bool $halfDays Whether a day may be taken by halves; never for one in hours
	 * @param bool $lapses Whether what is left lapses at Year close
	 * @param bool $needsApproval Whether its Requests go to a decider; without, they go straight to «Por registrar»
	 * @return DataResponse<Http::STATUS_CREATED, array{localLeaveType: RecursosHumanosLocalLeaveType}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Local leave type
	 * 403: The caller is not an HR officer
	 * 422: A field is missing or out of range, or another Leave type has the name
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/local-leave-types')]
	public function addLocalLeaveType(string $name, string $measure, string $unit, float $perYear, bool $halfDays = false, bool $lapses = false, bool $needsApproval = true): DataResponse {
		return $this->answer(fn (): array => ['localLeaveType' => $this->localLeaveTypes->add((string)$this->userId, $name, $measure, $unit, $perYear, $halfDays, $lapses, $needsApproval)],
			Http::STATUS_CREATED);
	}

	/**
	 * «Cambiar días por año»: an HR officer changes a Local leave type's days or hours per year by
	 * a new dated version, which Normativa lists; what was already granted and counted keeps its version
	 *
	 * @param string $id The Local leave type's id, `local-` and a number
	 * @param float $perYear Its days per year, from 0.5 to 366 in half days, or its hours, from 0.5 to 8784 in half hours
	 * @param string $from The day the version takes effect («vigente desde»), YYYY-MM-DD: today or later, and after its newest version's
	 * @return DataResponse<Http::STATUS_CREATED, array{localLeaveType: RecursosHumanosLocalLeaveType}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The Local leave type with its new version
	 * 403: The caller is not an HR officer
	 * 404: No Local leave type has that id
	 * 422: The day is not today or later, nor after the newest version's, or the days or hours are out of range
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/local-leave-types/{id}/versions', requirements: ['id' => 'local-\d+'])]
	public function changeLocalLeaveType(string $id, float $perYear, string $from): DataResponse {
		return $this->answer(fn (): array => ['localLeaveType' => $this->localLeaveTypes->change((string)$this->userId, $id, $perYear, $from)],
			Http::STATUS_CREATED);
	}

	/**
	 * «Personal › Totales»: the days of each Leave type in the current month or year, asked,
	 * approved, registered and pending, counted by each Request's dates, without withdrawn Requests
	 * or Sick leave; for HR officers and the Overview groups
	 *
	 * @param string $period 'month' for the current month, 'year' for the current year
	 * @param string|null $jefatura A Jefatura's uid: only the Requests of the people whose Jefatura it is; none for everyone
	 * @return DataResponse<Http::STATUS_OK, array{period: 'month'|'year', from: string, to: string, totals: list<RecursosHumanosTotal>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The period's first and last day and each Leave type's days, in «Nueva solicitud»'s order
	 * 403: The caller is neither an HR officer nor an Overview group member
	 * 422: The period is neither 'month' nor 'year'
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/totals')]
	public function totals(string $period = '', ?string $jefatura = null): DataResponse {
		return $this->answer(fn (): array => $this->requests->totals((string)$this->userId, $period, $jefatura));
	}

	/**
	 * «Ajustes › Grupos con vista general»: the Overview groups, whose members read everyone as HR
	 * does and write nothing, and every Nextcloud group; for Nextcloud's administrators
	 *
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<RecursosHumanosGroup>, choices: list<RecursosHumanosGroup>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The Overview groups and the groups to pick from, sorted by name
	 * 403: The caller is not a Nextcloud administrator
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/settings/overview-groups')]
	public function overviewGroups(): DataResponse {
		return $this->answer(fn (): array => $this->access->overviewGroups((string)$this->userId));
	}

	/**
	 * «Guardar grupos con vista general»: a Nextcloud administrator picks the Overview groups,
	 * replacing the earlier pick
	 *
	 * @param list<string> $groups The groups' ids; none leaves HR alone reading everyone
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<RecursosHumanosGroup>, choices: list<RecursosHumanosGroup>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The Overview groups now, and the groups to pick from
	 * 403: The caller is not a Nextcloud administrator
	 * 422: A group Nextcloud does not have
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/settings/overview-groups')]
	public function pickOverviewGroups(array $groups): DataResponse {
		return $this->answer(fn (): array => $this->access->pickOverviewGroups((string)$this->userId, $groups));
	}

	/**
	 * «Descargar planilla» of «Carga inicial»: the Excel template, a «Personas» row for each enabled
	 * account without a record and its «Instrucciones», with dropdowns that refuse other values
	 *
	 * @return DataDownloadResponse<Http::STATUS_OK, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The template, carga-inicial.xlsx
	 * 403: The caller is not an HR officer
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::READ_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/initial-load/template')]
	public function initialLoadTemplate(): DataDownloadResponse|DataResponse {
		try {
			return new DataDownloadResponse($this->initialLoad->template((string)$this->userId), 'carga-inicial.xlsx',
				'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
		} catch (Forbidden $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * «Revisar» of «Carga inicial»: every filled row of the uploaded template (multipart field
	 * `file`), checked, each accepted or refused with its reason; nothing is written
	 *
	 * @return DataResponse<Http::STATUS_OK, array{rows: list<RecursosHumanosInitialLoadRow>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The filled rows, in the sheet's order; a refused one carries its reason
	 * 403: The caller is not an HR officer
	 * 422: No file, one over 5 MB or not an Excel workbook, or one whose «Personas» sheet is missing, lacks a column or has more than 2000 filled rows
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/initial-load/preview')]
	public function previewInitialLoad(): DataResponse {
		return $this->answer(fn (): array => ['rows' => $this->initialLoad->preview((string)$this->userId, $this->uploaded(), InitialLoad::SHEET)]);
	}

	/**
	 * «Guardar» of «Carga inicial»: the uploaded template (multipart field `file`) checked again,
	 * and each accepted row saved: the record, its Regime from the start date, the year's grants
	 * and a «Carga inicial» Movement for each typed Balance they do not already give
	 *
	 * @return DataResponse<Http::STATUS_CREATED, array{rows: list<RecursosHumanosInitialLoadRow>, saved: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The filled rows, a refused one with its reason, and how many records were saved
	 * 403: The caller is not an HR officer
	 * 422: No file, one over 5 MB or not an Excel workbook, or one whose «Personas» sheet is missing, lacks a column or has more than 2000 filled rows
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/initial-load')]
	public function applyInitialLoad(): DataResponse {
		return $this->answer(fn (): array => $this->initialLoad->apply((string)$this->userId, $this->uploaded(), InitialLoad::SHEET), Http::STATUS_CREATED);
	}

	/**
	 * «Revisar» of «Planilla de respaldo»: every filled row of the uploaded Record sheet (multipart
	 * field `file`) checked as the Initial load checks its rows, nothing written. A row of a record
	 * must keep its record's columns and lists each Balance it changes; a row that changes none is
	 * left out
	 *
	 * @return DataResponse<Http::STATUS_OK, array{rows: list<RecursosHumanosInitialLoadRow>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The rows that change something, in the sheet's order; a refused one carries its reason
	 * 403: The caller is not an HR officer
	 * 422: No file, one over 5 MB or not an Excel workbook, or one whose «Saldos» sheet is missing, lacks a column or has more than 2000 filled rows
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/record-sheet/preview')]
	public function previewRecordSheet(): DataResponse {
		return $this->answer(fn (): array => ['rows' => $this->initialLoad->preview((string)$this->userId, $this->uploaded(), InitialLoad::BALANCE_SHEET)]);
	}

	/**
	 * «Guardar» of «Planilla de respaldo»: the uploaded Record sheet (multipart field `file`) checked
	 * again; each accepted row of a record saves a correction for each Balance it changes, and each
	 * accepted row of an account without one completes its record as the Initial load does
	 *
	 * @return DataResponse<Http::STATUS_CREATED, array{rows: list<RecursosHumanosInitialLoadRow>, saved: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 201: The rows that change something, a refused one with its reason, and how many rows were saved
	 * 403: The caller is not an HR officer
	 * 422: No file, one over 5 MB or not an Excel workbook, or one whose «Saldos» sheet is missing, lacks a column or has more than 2000 filled rows
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::WRITE_LIMIT, period: self::PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/record-sheet')]
	public function applyRecordSheet(): DataResponse {
		return $this->answer(fn (): array => $this->initialLoad->apply((string)$this->userId, $this->uploaded(), InitialLoad::BALANCE_SHEET), Http::STATUS_CREATED);
	}

	/** The uploaded file's path, sent as the multipart field `file`; null when none arrived whole. */
	private function uploaded(): ?string {
		$file = $this->request->getUploadedFile('file');
		return is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK ? (string)$file['tmp_name'] : null;
	}

	/**
	 * What $action answers, or the refusal it threw as aps-common's `{message}`.
	 *
	 * @param callable(): array<string, mixed> $action
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_CREATED, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 */
	private function answer(callable $action, int $status = Http::STATUS_OK): DataResponse {
		try {
			return new DataResponse($action(), $status);
		} catch (Forbidden $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (Refused $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}
}
