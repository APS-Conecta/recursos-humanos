<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos;

/**
 * The shapes the OCS API answers with, for openapi.json. A `leaveType` is a Legal leave type's
 * value, a Local leave type's `local-` id, `absenceNotice` or `sickLeave`; a Request's is
 * `absent` for a Sick leave read by anyone but its person and HR. A quantity (`days`,
 * `balance`, `quantity`) is in its Leave type's `measure`, days or hours.
 *
 * @psalm-type RecursosHumanosAccount = array{
 *     uid: string,
 *     name: string,
 * }
 *
 * @psalm-type RecursosHumanosPersonItem = array{
 *     uid: string,
 *     name: string,
 *     cargos: list<string>,
 *     complete: bool,
 *     regime: 'estatutoAps'|'honorarios'|null,
 *     jefatura: ?RecursosHumanosAccount,
 *     director: bool,
 * }
 *
 * @psalm-type RecursosHumanosRegimeLine = array{
 *     regime: 'estatutoAps'|'honorarios',
 *     from: string,
 * }
 *
 * @psalm-type RecursosHumanosTrailStep = array{
 *     kind: 'default'|'completed'|'regime'|'jefatura'|'startDate'|'priorService'|'shift',
 *     actor: RecursosHumanosAccount,
 *     at: int,
 *     regime: 'estatutoAps'|'honorarios'|null,
 *     from: ?string,
 *     startDate: ?string,
 *     priorMonths: ?int,
 *     reason: ?string,
 *     jefatura: ?RecursosHumanosAccount,
 *     shift: ?bool,
 * }
 *
 * @psalm-type RecursosHumanosRuleVersion = array{
 *     rule: string,
 *     version: int,
 *     title: string,
 *     summary: string,
 *     basis: string,
 *     from: string,
 *     establishmentRule: bool,
 * }
 *
 * @psalm-type RecursosHumanosMovement = array{
 *     id: int,
 *     leaveType: string,
 *     leaveTypeTitle: string,
 *     period: int,
 *     date: string,
 *     kind: 'grant'|'serviceRise'|'use'|'cancellation'|'initialLoad'|'yearClose'|'correction',
 *     quantity: float,
 *     actor: ?RecursosHumanosAccount,
 *     reason: string,
 *     request: ?int,
 *     ruleVersion: ?array{rule: string, version: int, title: string},
 * }
 *
 * @psalm-type RecursosHumanosRecountLine = array{
 *     year: int,
 *     leaveType: string,
 *     leaveTypeTitle: string,
 *     measure: 'days'|'hours',
 *     days: float,
 *     closed: bool,
 * }
 *
 * @psalm-type RecursosHumanosRecountOfferLine = RecursosHumanosRecountLine&array{
 *     uid: string,
 *     name: string,
 * }
 *
 * @psalm-type RecursosHumanosRecountOffer = array{
 *     id: int,
 *     from: string,
 *     versions: list<array{rule: string, version: int, title: string, from: string, loadedAt: int}>,
 *     state: 'open'|'confirmed'|'dismissed',
 *     reason: ?string,
 *     settledBy: ?RecursosHumanosAccount,
 *     settledAt: ?int,
 * }
 *
 * @psalm-type RecursosHumanosBalance = array{
 *     leaveType: string,
 *     leaveTypeTitle: string,
 *     measure: 'days'|'hours',
 *     period: int,
 *     unit: 'habiles'|'corridos',
 *     halves: bool,
 *     balance: float,
 *     granted: float,
 *     available: float,
 * }
 *
 * @psalm-type RecursosHumanosDays = array{
 *     year: int,
 *     serviceMonths: int,
 *     annualLeaveFrom: ?string,
 *     nextRise: ?array{on: string, years: int, days: float},
 *     balances: list<RecursosHumanosBalance>,
 *     periods: list<RecursosHumanosBalance>,
 *     missing: list<'administrativeDays'>,
 * }
 *
 * @psalm-type RecursosHumanosDecider = array{
 *     capacity: 'delegation'|'standIn'|'director'|'subdirector'|'external',
 *     accounts: list<RecursosHumanosAccount>,
 *     standsInFor: ?RecursosHumanosAccount,
 * }
 *
 * @psalm-type RecursosHumanosStandIn = array{
 *     id: int,
 *     standIn: RecursosHumanosAccount,
 *     from: string,
 *     to: string,
 *     setBy: RecursosHumanosAccount,
 *     setAt: int,
 * }
 *
 * @psalm-type RecursosHumanosPerson = RecursosHumanosPersonItem&array{
 *     startDate: string,
 *     priorMonths: int,
 *     shift: bool,
 *     regimes: list<RecursosHumanosRegimeLine>,
 *     trail: list<RecursosHumanosTrailStep>,
 *     days: RecursosHumanosDays,
 *     movements: list<RecursosHumanosMovement>,
 *     decider: RecursosHumanosDecider,
 *     standIns: list<RecursosHumanosStandIn>,
 * }
 *
 * @psalm-type RecursosHumanosHoliday = array{
 *     date: string,
 *     name: string,
 *     scope: 'national'|'regional'|'local',
 *     source: 'shipped'|'online'|'hr',
 *     id: ?int,
 * }
 *
 * @psalm-type RecursosHumanosHolidayRefresh = array{
 *     checkedOn: ?string,
 *     failedOn: ?string,
 * }
 *
 * @psalm-type RecursosHumanosSkippedDay = array{
 *     date: string,
 *     reason: 'weekend'|'holiday',
 *     name: ?string,
 *     scope: 'national'|'regional'|'local'|null,
 *     source: 'shipped'|'online'|'hr'|null,
 * }
 *
 * @psalm-type RecursosHumanosYearCount = array{
 *     year: int,
 *     days: float,
 * }
 *
 * @psalm-type RecursosHumanosCount = array{
 *     days: float,
 *     counted: list<string>,
 *     skipped: list<RecursosHumanosSkippedDay>,
 *     years: list<RecursosHumanosYearCount>,
 * }
 *
 * @psalm-type RecursosHumanosAvailable = array{
 *     year: int,
 *     balance: float,
 *     inFlight: float,
 *     available: float,
 * }
 *
 * @psalm-type RecursosHumanosPreview = RecursosHumanosCount&array{
 *     to: string,
 *     unit: 'habiles'|'corridos',
 *     errors: list<string>,
 *     warnings: list<string>,
 *     available: list<RecursosHumanosAvailable>,
 * }
 *
 * @psalm-type RecursosHumanosAccumulationPreview = array{
 *     year: int,
 *     days: float,
 *     unit: 'habiles'|'corridos',
 *     errors: list<string>,
 *     warnings: list<string>,
 * }
 *
 * @psalm-type RecursosHumanosLeaveType = array{
 *     id: string,
 *     title: string,
 *     balance: bool,
 *     unit: 'habiles'|'corridos'|null,
 *     days: ?float,
 *     relationships: list<array{id: 'child'|'spouse'|'childInGestation'|'parentOrSibling', title: string, unit: 'habiles'|'corridos', days: ?float}>,
 *     measure: 'days'|'hours',
 *     needsApproval: bool,
 * }
 * @psalm-type RecursosHumanosLocalLeaveType = array{
 *     id: string,
 *     name: string,
 *     measure: 'days'|'hours',
 *     unit: 'habiles'|'corridos',
 *     perYear: float,
 *     halfDays: bool,
 *     lapses: bool,
 *     needsApproval: bool,
 *     versions: list<array{version: int, perYear: float, from: string}>,
 * }
 *
 * @psalm-type RecursosHumanosDelegation = array{
 *     number: string,
 *     date: string,
 *     recordedBy: RecursosHumanosAccount,
 *     recordedAt: int,
 * }
 *
 * @psalm-type RecursosHumanosRequestStep = array{
 *     kind: 'asked'|'approved'|'rejected'|'adjusted'|'registered'|'withdrawn'|'cancellationAsked'|'cancellationConfirmed'|'cancellationNotConfirmed'|'cancellationRegistered'|'informed'|'acknowledged',
 *     actor: RecursosHumanosAccount,
 *     at: int,
 *     capacity: 'delegation'|'standIn'|'director'|'subdirector'|null,
 *     standsInFor: ?RecursosHumanosAccount,
 *     delegation: ?RecursosHumanosDelegation,
 *     note: ?string,
 *     days: ?float,
 * }
 *
 * @psalm-type RecursosHumanosRequest = array{
 *     id: int,
 *     person: array{uid: string, name: string, cargos: list<string>, shift: bool},
 *     kind: 'leave'|'accumulation',
 *     leaveType: string,
 *     leaveTypeTitle: string,
 *     relationship: 'child'|'spouse'|'childInGestation'|'parentOrSibling'|null,
 *     from: string,
 *     to: string,
 *     unit: 'habiles'|'corridos',
 *     half: 'morning'|'afternoon'|null,
 *     measure: 'days'|'hours',
 *     days: float,
 *     adjustedDays: ?float,
 *     years: list<RecursosHumanosYearCount>,
 *     counted: list<string>,
 *     skipped: list<RecursosHumanosSkippedDay>,
 *     state: 'pending'|'approved'|'rejected'|'registered'|'withdrawn'|'cancelled'|'informed'|'acknowledged',
 *     cancellation: 'asked'|'confirmed'|'notConfirmed'|null,
 *     outsideDocument: ?array{number: string, date: string},
 *     folio: ?int,
 *     comment: ?string,
 *     writtenSignature: ?array{givenNames: string, surnames: string},
 *     enteredBy: ?RecursosHumanosAccount,
 *     late: bool,
 *     decider: ?RecursosHumanosDecider,
 *     available: list<RecursosHumanosAvailable>,
 *     warnings: list<string>,
 *     ruleVersions: list<RecursosHumanosRuleVersion>,
 *     trail: list<RecursosHumanosRequestStep>,
 *     overlap?: list<RecursosHumanosRequestLine>,
 * }
 *
 * @psalm-type RecursosHumanosRequestLine = array{
 *     id: int,
 *     person: RecursosHumanosAccount,
 *     leaveType: string,
 *     leaveTypeTitle: string,
 *     from: string,
 *     to: string,
 *     unit: 'habiles'|'corridos',
 *     measure: 'days'|'hours',
 *     days: float,
 *     state: 'pending'|'approved'|'rejected'|'registered'|'withdrawn'|'cancelled'|'informed'|'acknowledged',
 * }
 *
 * @psalm-type RecursosHumanosTeamMember = RecursosHumanosPersonItem&array{
 *     days: RecursosHumanosDays,
 *     pending: list<RecursosHumanosRequestLine>,
 *     absences: list<RecursosHumanosRequestLine>,
 * }
 *
 * @psalm-type RecursosHumanosStaffEntry = RecursosHumanosPersonItem&array{
 *     days: ?RecursosHumanosDays,
 * }
 *
 * @psalm-type RecursosHumanosTotal = array{
 *     leaveType: string,
 *     leaveTypeTitle: string,
 *     measure: 'days'|'hours',
 *     asked: float,
 *     approved: float,
 *     registered: float,
 *     pending: float,
 * }
 *
 * @psalm-type RecursosHumanosInitialLoadRow = array{
 *     row: int,
 *     uid: string,
 *     name: ?string,
 *     reason: ?string,
 *     jefatura: ?array{before: ?RecursosHumanosAccount, after: ?RecursosHumanosAccount},
 *     balances: list<array{leaveType: string, leaveTypeTitle: string, period: int, balance: float}>,
 *     recount: list<RecursosHumanosRecountLine>,
 * }
 *
 * @psalm-type RecursosHumanosGroup = array{
 *     id: string,
 *     name: string,
 * }
 */
class ResponseDefinitions {
}
