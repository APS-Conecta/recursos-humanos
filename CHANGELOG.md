# Changelog

All notable changes to `APS-Conecta/recursos-humanos` are recorded here.

Format: [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/).
Versioning: [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.4.1] - 2026-12-26

### Added

- The preview of «Carga inicial» and of a corrected Record sheet names the Jefatura of each row that changes it, before
  and after (#158).

### Changed

- «Recursos Humanos» starts on Nextcloud's spinner; if it has not started after 20 seconds, a line says that it could
  not load and what to do (#166).
- Every wait shows the same spinner, in the middle of a page that only waits, and the button that saves, sends or
  downloads shows a small one beside its label until the answer arrives (#166).
- CI runs the org's shared loading check: a loading text or a spinner of the app's own fails the pull request (#167).
- The development instance listens on port 8086, which no other app of the organization uses, and `make test`,
  `make deps`, `make format` and `make openapi` write in the checkout as the person who runs them, so `make aps-drift`
  passes after them (#172).

### Fixed

- A background-job worker reads the Public holidays and counts each Request's days again for each job, so the Record
  sheet's totals and the holiday refresh follow a Public holiday added or removed after the worker started (#155).
- A download of the Record sheet begun before the app rewrites it ends with the sheet it began with: the new sheet is
  written beside the old one and takes its place whole (#173).
- In «Permisos locales», each Local leave type has its own form for a new version: opening, saving or cancelling one
  leaves what was typed in the others (#177).
- When the Recount of an open Recount offer can't be loaded, only the refusal shows, with no spinner beside it (#177).
- On a phone, the chips of a Request in «Por decidir» and «Por registrar» stay inside its card: they go below the
  person's name when they do not fit beside it (#177).

## [0.4.0] - 2026-12-25

### Added

- «Carga inicial» proposes a Jefatura for each record without one: its template starts the empty «Jefatura (cuenta)»
  cell as the admin of the person's Team group, their sector's or unidad's jefatura. HR keeps, changes or empties it,
  and only «Guardar» saves it. The cell stays empty for a person in no Team group or in several, for a group without
  exactly one enabled admin, and for the admin themselves (#78).

### Fixed

- «Ajustes» opened at `#ajustes` loads the rules, the Local leave types, the Public holidays and the Delegation once
  the viewer's roles arrive, so an HR officer need not open the page again (#130).
- «Mis días» and the person sidebar name a `holidayReturn` Movement «Devolución por feriado», as the Cartola and the
  Record sheet do (#140).
- An upload of the «Carga inicial» workbook reads each of its parts only up to the size its zip declares, and
  refuses a workbook whose part inflates past that size as «El archivo no es una planilla Excel (.xlsx).» (#143).
- A background-job worker reads the Rule book again for each job, so the Record sheet's rewrite and the hourly jobs
  know a Local leave type added, or a Rule version loaded, after the worker started (#153).

## [0.3.0] - 2026-12-23

### Changed

- «Carga inicial» corrects records in bulk (#118): its template has one row per record with its current values, and the
  new column «Turno». A changed start date, prior public service or Regime shows its Recount in the preview and is saved
  as that correction, with the reason «Carga inicial»; a Regime is changed only on a record with one Regime line. A
  Balance HR changes stays as typed; one left as downloaded takes the Recount. A corrected Record sheet, whose «Saldos»
  gain «Turno», is read the same way, so its changed Balances are «Carga inicial» Movements. An account without a record
  is refused. API v1 adds `recount` to a row.

### Added

- Every enabled account has its record (#114): the app makes it with default values (start date = that day, Estatuto
  APS from then, no prior public service, shift or Jefatura, and the grants due by then) when the account is created,
  on upgrade and, for any still missing one, in an hourly job; `occ recursos_humanos:default-records [--date=]` makes
  a day's. The record's trail says the app made it, as the step `default`.
- A person whose Administrative days HR has yet to set can ask for the Leave types that keep no Balance (#114).
- A start date correction moves the Regime line that began on the old start date, and «Cambiar régimen» dated on the
  start date replaces that line's Regime (#114).
- «También ausentes esos días» (#122): a Request's decider sees, on its «Por decidir» card and its sidebar, the other
  people under the same Jefatura (without a Jefatura: the others without one) who are away on its days, waiting
  Requests marked and a Sick leave only as «Ausente». It never blocks deciding. API v1 adds `overlap` to a Request
  its decider reads.
- «Descargar cartola» in «Mis días» and the person sidebar (#124): the «Cartola de días» PDF of a year, from the start
  date's year to this year, with each Leave type's Balance and Available days, the year's Movements and the day it is
  printed, for whoever reads the record. API v1 adds `GET /api/v1/people/{uid}/cartola`.
- The written signature (#115): every new Request, Accumulation, Absence notice, on-behalf Request and Sick leave
  takes «Nombres» and «Apellidos», each required and up to 200 characters. The Request keeps them and the Receipt
  prints them as «Firma escrita»; API v1 reads them as `writtenSignature`, null on a Request made without one.
- Out-of-office during absences (#123): Nextcloud shows a person «Ausente hasta el …» on their current or next absence,
  never its reason, with a Jefatura's Stand-in as replacement; absences with only non-working days between them read as
  one, and an out-of-office the person set is left alone. It moves at once when an absence changes, an hourly job
  catches the rest, and `occ recursos_humanos:out-of-office [--date=]` brings every one up to a day.
- «Corregir servicio anterior» (#116): HR corrects a person's prior public service with a reason, after the Recount
  previews each year's difference; confirming writes the Recount's Movements and a trail step. API v1 adds
  `POST /api/v1/people/{uid}/prior-service`, `GET …/prior-service/recount` and the trail step `priorService` with its
  `priorMonths`.
- «Cambiar turno» in a person's sidebar in «Personal» (#117): HR officers set whether the person works shifts, and the
  record's trail names who changed it and when. API v1 adds `POST /api/v1/people/{uid}/shift`, and each trail step
  carries `shift`.
- Reminders of waiting Requests (#121): a Request undecided for 2 working days reminds its decider once, and a Request
  waiting 2 working days to be Registered, approved or the Director's own, reminds the HR officers once. Weekends and
  Public holidays do not count. An hourly job sends them, and `occ recursos_humanos:reminders [--date=]` sends a day's.
- «Pedir días» on the «Mis días» dashboard widget opens «Recursos Humanos» with the request form open (#125).
- «Puesta en marcha» at the top of «Ajustes» (#120), for HR officers and administrators: a line while nobody is in
  the group `role-recursos-humanos`, while nobody is in `role-director-cesfam` and while no Delegation is recorded,
  each saying who fixes it; with nothing missing there is no list. API v1 reads it at `GET /api/v1/settings/setup`.

### Changed

- **Breaking, once:** API v1 changes in place (#112; ADR 0007). The `{rut}` segment of the `/api/v1/people/{rut}…`
  routes is the account id, `{uid}`; operation ids stay. The preview, the Request and the Sick leave take `uid` where
  they took `rut`. Asking a Request (on behalf and an Absence notice included), an Accumulation and a Sick leave also
  require `givenNames` and `surnames`, the written signature (#115). The person shapes, «En nombre de», the Initial load rows and the events carry no RUT, and the events
  name the person by `uid`. The owner made this a one-time exception to «API v1 only grows» and to the rule that a
  shipped route is never renamed: the app keeps no RUT.
  The person shapes carry no `givenNames` or `surnames`, only the account and its name, (#113).
- The account keys each person's record (#112). «Personal», the Receipt, the Record sheet and the Initial load ask and
  show no RUT; «Personal» searches by name, account or cargo, and the Initial load matches its
  rows by account.
- The record's name is the account's name (#113): the app asks no nombres or apellidos for it, the record follows
  its account's display name and keeps the last one once the account is deleted, and the Record sheet, the Receipt and
  the Initial load show it, with no nombres or apellidos columns.
- While no Delegation is recorded, the Director decides the Requests of a person with a Jefatura or a Stand-in, or the
  Subdirector when the Director is away; recording the Delegation hands the waiting Requests to the Jefaturas and
  Stand-ins (#119).
- «Mis días» counts an acknowledged Absence notice from today on as a coming absence, beside a Registered one (#106).

### Removed

- «Completar ficha» and `POST /api/v1/people`, the route that completed a record, with the «Falta completar» of an
  account without one (#114), within the one-time change of API v1 above.
- The RUT, its verifier-digit check and its uniqueness: the upgrade drops the column and its unique index (#112).
- The typed nombres and apellidos of each record: the upgrade drops the columns (#113).

## [0.2.0] - 2026-12-22

### Added

- The «Mis días» dashboard widget (#90; APS-Conecta/IntraVox#34), `recursos_humanos-mis-dias`, all of it the
  viewer's own: their next Registered absence, this year's Available days of each of their Leave types, then their
  later Registered absences, for any page that shows Nextcloud dashboard widgets, such as IntraVox's app block. For a
  Jefatura or a Stand-in it first lists the Requests waiting for their decision and the team members absent today, by
  their dates only (#91); the app opens «Mi equipo» at `#mi-equipo`.

## [0.1.3] - 2026-12-19

### Changed

- The aps-common copies in `vendor/aps/common/src/` follow aps-common: `RefusesOcs`, the shared 422 refusal for OCS
  controllers, comes in and nothing uses it yet, and the docblocks of `Refusal` and `Refuses` follow it (#99).

## [0.1.2] - 2026-12-19

### Changed

- Documentation, CI and aps-common copies: AGENTS.md opens with the org's shared agent rules, rendered again at later
  commits, and CI runs the org's agent rules check (#81, #82, #85); CI runs the org's shared voice check, pinned by
  commit SHA, and StringsTest drops its «usted» rule, which that check covers (#83, #84); the Makefile's audit-log
  comment names the technique, not its source repo (#77); and the aps-common copies follow aps-common (#87, #89,
  #94).

## [0.1.1] - 2026-12-08

### Changed

- One code style per language, each language's standard tool as shipped: JavaScript and Vue with Nextcloud's ESLint
  config, on the host after `npm ci`; PHP with Nextcloud's coding standard through php-cs-fixer and shell with
  ShellCheck, both in the test image. `make style` runs every check before it fails, so one run names every line to
  change, and `make test` runs it first. `make format` writes what the tools fix; ShellCheck fixes nothing, so what it
  finds is changed by hand. One reformat commit brings the code to that style, and `.git-blame-ignore-revs` lists it
  for `git blame` to skip (#69).

### Fixed

- The Record sheet rewrite and an Overview-group pick change only the grants «Recursos Humanos» owns on
  «Unidades/Recursos Humanos»: HR's cargo group's and the Overview groups'. Every other group keeps its grant, such as
  the one the suite's install gives the directorate's cargos, and a group taken out of the Overview groups loses its
  grant (#65).

## [0.1.0] - 2026-12-01

### Added

- «Recursos Humanos» in the suite menu, opening on «Mis días» and «Mis solicitudes», both empty for now.
- API v1 `GET me`: the caller's account and the roles their cargo groups give (HR officer, Director, Subdirector).
- «Personal» for HR officers: every account with its person record, keyed by RUT, «Falta completar» until HR fills
  «Completar ficha»; «Cambiar régimen» adds a dated Regime line with its reason. API v1 `GET people`,
  `GET people/{rut}`, `POST people` and `POST people/{rut}/regimes`.
- The national Public holiday list for 2026 and 2027, shipped with the app. API v1 `GET holidays?year=`.
- «Nueva solicitud»: a range calendar with weekends and Public holidays marked, and the live count of días hábiles.
  API v1 `GET requests/preview`: the days counted, the days skipped with their reason and holiday name, and the days
  per year, in días hábiles or días corridos.
- «Ajustes › Normativa»: the Rule versions the app applies, read-only, loaded from the file it ships on install and
  on every upgrade. API v1 `GET rules`.
- The Ledger: each Balance is the sum of its Movements. A record under the Estatuto APS receives the year's Annual
  leave (15, 20 or 25 días hábiles by Years of service, from more than one year of service, rising on the day a step
  is reached), Administrative days and Training, written as they fall due by an hourly job or
  `occ recursos_humanos:grants`. A mid-year joiner is «Falta completar» until HR sets their Administrative days.
- «Mis días» shows this year's Balances, Years of service and the next rise; the person sidebar gains «Movimientos».
  API v1: `GET me` and `GET people/{rut}` carry the record's Balances and Movements;
  `POST people/{rut}/administrative-days`.
- The first end-to-end Request. A person asks for Annual leave or Administrative days in «Nueva solicitud», which
  shows what stays Available and why a send would be refused: an incomplete record, honorarios, Annual leave before
  the first year of service, an overlap with another Request in flight, or more than Available in one of its years.
  Available is the Balance minus the Requests in flight; only registration will change the Balance. The assigned
  Jefatura decides «por delegación del Director/a» in «Por decidir», oldest first, with Available before and after;
  without a Jefatura the Director decides «como Director/a». A rejection needs a written reason, Annual leave too,
  by the establishment Rule version «Feriado legal: la jefatura puede rechazarlo con motivo». Each Request keeps its
  trail with each decision's capacity and Delegation, and the Rule versions it was counted with. Nextcloud
  notifications reach the decider when someone asks and the person when it is decided. «Mis solicitudes» lists the
  person's Requests with their sidebar; «Ajustes › Delegación» records the Director's Delegation. API v1:
  `GET requests`, `POST requests`, `GET requests/{id}`, `GET decisions`, `POST requests/{id}/approval`,
  `POST requests/{id}/rejection`, `GET` and `POST settings/delegation`; `GET requests/preview` takes an optional
  `leaveType`, which sets the unit, and answers the unit, the refusal reasons and Available; `GET me` adds the
  Jefatura role, Available on each Balance and who decides the person's Requests.
- «Por registrar» for HR officers: the approved Requests, oldest first, with the Balance before and after each.
  Registering gives the Request its Receipt folio and writes one «Uso» Movement per year it touches; only then does
  the Balance change, and the person is notified. For shift staff, HR may first change the days counted, with a
  required reason the trail keeps beside «la app contó N», never above Available, by the establishment Rule version
  «Personal de turno: se cuenta de lunes a viernes», which the Request then cites. API v1: `GET registrations`,
  `POST requests/{id}/registration` and `POST requests/{id}/adjustment`; a Request adds `folio`, `adjustedDays` and
  the person's `shift`, a trail step its `days`, and a Movement the `request` it came from.
- Withdraw and Cancellation. From the Request sidebar, the person withdraws («Desistir») a Request nobody has decided
  yet: no Movement, Available frees its days, and the decider is notified. Before an approved or Registered
  Request's first day, the person asks for its Cancellation («Pedir anulación»); the decider confirms it or not in
  «Por decidir», not confirming with a required reason the person reads, which leaves the Request as it was. HR
  registers a confirmed Cancellation from «Por registrar»: the Request is cancelled and, when it was Registered, one
  «Anulación» Movement gives back the days of each «Uso». The decider hears of the Withdraw and of the asked
  Cancellation; the person of a Cancellation not confirmed and of a registered one. «Mis solicitudes» filters by
  Todas · En curso · Registradas · Rechazadas, desistidas o anuladas. API v1: `POST requests/{id}/withdrawal`,
  `POST requests/{id}/cancellation`, `POST requests/{id}/cancellation/confirmation`,
  `POST requests/{id}/cancellation/non-confirmation` and `POST requests/{id}/cancellation/registration`; a Request
  adds its `cancellation`; `GET decisions` adds the asked Cancellations and `GET registrations` the confirmed ones;
  new states `withdrawn` and `cancelled`, five trail step kinds and the Movement kind `cancellation`.
- The other Legal leave types, each from its Rule version: Training (5 días hábiles a year, off its Balance), unpaid
  leave «Sin goce de remuneraciones» (90 días corridos a year across the person's unpaid leave in flight or
  Registered, refused above), and the fixed-length marriage or civil union (5 días hábiles, with a warning that never
  refuses when it starts within 30 days), bereavement by relationship (10 or 7 días corridos, 7 or 4 días hábiles)
  and birth (5 días hábiles), whose last day the app finds from the first. Types without a Balance write no Movement
  on registration. An HR officer, or the person's Jefatura, enters a Request on the person's behalf from «En nombre
  de»: it is the person's, goes through the same flow, and keeps who entered it, shown in the trail. A Request whose
  first day has passed is allowed and carries the «Ingresada después» chip. API v1: `GET leave-types` and
  `GET requests/on-behalf`; `GET requests/preview` and `POST requests` take `relationship` and `rut`, and `to` is
  optional for a fixed-length type; the preview adds `to` and `warnings`, and a Request adds `relationship`,
  `enteredBy` and `late`.
- Local leave types. In «Ajustes › Permisos locales» an HR officer adds the establishment's own permisos: a name,
  counted in days or hours, in días hábiles or días corridos, its days or hours per year, and whether it allows half
  days, lapses at Year close and needs approval. The staff under the Estatuto APS get this year's days or hours at once
  by a grant Movement, and each 1 January after; the type appears in «Mis días» and in «Nueva solicitud», where an
  hour-based type takes one day and its hours. A type that needs no approval goes straight to «Por registrar».
  «Cambiar días por año» adds a version with its «vigente desde», today or later, which Normativa lists as an
  establishment rule; what was already granted and counted keeps its version. API v1: `GET` and
  `POST local-leave-types` and `POST local-leave-types/{id}/versions`; `GET requests/preview` and `POST requests` take
  `hours`; a Leave type's id is a Legal leave type's value or a Local one's `local-` id; a Balance, a Request and a
  Movement add `leaveTypeTitle`, a Balance and a Request their `measure`, and `GET leave-types` each type's
  `measure` and `needsApproval`.
- Honorarios notices and Sick leave (#12). A person on honorarios asks for no Leave type but informs an absence
  («Aviso de ausencia») in «Nueva solicitud»: it keeps no Balance, waits «Informada» in their Jefatura's «Por
  decidir», who is notified and acknowledges it («Tomar conocimiento»); an Absence notice under the Estatuto APS is
  refused. From the person sidebar, an HR officer records a Sick leave («Registrar licencia médica») by its dates
  alone, in días corridos: it is Registered at once and writes no Movement, and over a Registered Annual leave it gives
  no day back, which its trail says by the new establishment Rule version «Una licencia médica no suspende el feriado
  legal» that it cites. Everyone but the person and HR reads a Sick leave as «Ausente» with its dates; only HR
  corrects it. Normativa adds the Rule versions «Aviso de ausencia a honorarios», «Licencia médica» and that
  establishment rule. API v1: `POST requests/{id}/acknowledgement` and `POST sick-leaves`; `POST requests` takes
  `absenceNotice`; `GET leave-types` lists it last; `GET decisions` adds the Absence notices to acknowledge; new
  states `informed` and `acknowledged`, two trail step kinds, and the Leave types `absenceNotice` and `sickLeave`, read
  as `absent` by anyone but the person and HR.
- Deciders (#13). From the person sidebar, an HR officer assigns or changes a person's Jefatura («Asignar jefatura»),
  and their pending Requests go to the new decider at once; and names a Stand-in for a Jefatura and a date range
  («Nombrar subrogante»), who is notified with the dates. While it runs, the Jefatura's people's Requests reach the
  Stand-in, who decides «como subrogante de» the Jefatura on the Director's Delegation. An absent Jefatura (a Registered
  Request covers today, or the account is disabled) passes to the Director, and an absent Director to the Subdirector,
  marked «(S)»; such a decision cites the new establishment Rule version «Subrogancia de jefaturas y de la Dirección».
  The Director's own Request waits in «Por registrar», HR is notified, and registering it takes the outside document's
  number and date. «Por decidir» shows for a Stand-in and the Subdirector. «Personal», the person sidebar and its
  Jefatura picker show «Decisión externa» for the Director's cargo group. API v1: `POST people/{rut}/jefatura`, `POST
  people/{rut}/stand-ins` and `POST requests/{id}/outside-registration`, with `documentNumber` and `documentDate`; `GET
  me` adds the role `standIn`; a person adds `standIns` and `director`, a decider and a trail step add `standsInFor`, a
  Request adds `outsideDocument`, the capacities `standIn` and `subdirector`, and the person trail kind `jefatura`.
- «Mi equipo» (#14). A Jefatura, or a Stand-in while their range runs, sees their people (the Stand-in left out) with
  this year's Saldo and Disponible of Annual leave and Administrative days, their Requests waiting for a decision and
  their next absences, a Sick leave as «Ausente»; a row opens the person sidebar, read-only, with its Movements. Each
  card in «Por decidir» lists the people who share its person's Jefatura and are away on overlapping dates: an
  approved or Registered Request, or an informed or acknowledged Absence notice. The menu's pages are one list in
  `App.vue`. API v1: `GET team`; `GET people/{rut}` opens a team's records to their Jefatura and an active Stand-in;
  `GET decisions` adds `away`.
- Overview groups, a read-only «Personal» and its totals (#15). A Nextcloud administrator picks the Overview groups in
  «Ajustes › Grupos con vista general»; their members see «Personal» and every person's record and Requests, a Sick
  leave as «Ausente», and write nothing. «Personal» shows each person's Years of service and this year's Saldo and
  Disponible, and «Totales»: the days of each Leave type in the current month or year, asked, approved, registered and
  pending, counted by each Request's dates, filterable by Jefatura, without withdrawn Requests or Sick leave. «Mis
  días» lists the person's own Movements. API v1: `GET totals`, `GET` and `POST settings/overview-groups`; `GET me`
  adds the roles `overview` and `administrator`; each `GET people` entry adds `days`.
- Regional and local Public holidays, the holiday refresh and the holiday Recount (#17). In «Ajustes › Días feriados»
  HR adds and removes a year's regional and local days and reads «Lista nacional incluida en la aplicación · revisada
  en línea el …», with a warning while the last refresh failed. The holiday refresh adds the online list's late
  additions to the national list, one call per run: an hourly job runs it on its first run after install, each
  1 December and 2 January and weekly in December and January, and `occ recursos_humanos:holidays [--year=]` at once.
  A change to the list recounts each Request that covers the day, but an ended one, a Sick leave, an hour-based one and
  one whose days HR adjusted: its days follow the new count, a Registered one that keeps a Balance gets the day back by
  a «Devolución por nuevo día feriado» Movement (or gives it again when a day is removed), and the person is notified,
  and HR too when a Movement is written. API v1: `POST holidays` and `POST holidays/{id}/removal`; `GET
  holidays` adds `refresh`, and each holiday and skipped day adds `scope` and `source`, a holiday `id`; the Movement
  kind `holidayReturn`.
- Half days, 31 December, the 10-day block and Accumulation (#9). An Administrative day, or a Local leave type that
  allows half days, is asked whole or as a half day, morning or afternoon, which counts 0,5 and counts no day on a
  weekend or a Public holiday (Rule version «Medio día»); the holiday Recount keeps a half day's half. A Request across
  31 December takes each day from its own year: next year's Balance is what its Year close will grant, and registering
  writes one «Uso» Movement per year, each in its own year's period. A split Annual leave that leaves no room for a part
  of at least 10 días hábiles in its year shows a warning, in the form and to the Jefatura, and never refuses (Rule
  version «Feriado legal: un bloque de al menos 10 días»). «Pedir acumulación del feriado legal» asks to carry this
  year's unused Annual leave into the next year: once a year, decided and registered like any Request, taking no days
  (Rule version «Feriado legal: acumulación»). The form shows a Saldo / Disponible / Pides / Queda table per year. API
  v1: `GET requests/accumulation/preview` and `POST requests/accumulation`; `GET requests/preview` and `POST requests`
  take `half`; a Request adds `kind`, `half` and `warnings`; a Balance adds `period` and `halves`, and `GET me` and
  `GET people/{rut}` add `days.periods`, the Balance of every open period.
- «Ajustes › Carga inicial» (#19): HR downloads an Excel template with a «Personas» row for each enabled account
  without a record and an «Instrucciones» sheet, its Régimen and Jefatura dropdowns refusing other values; fills each
  person's RUT, names, start date, prior service, Jefatura, Regime, this year's Balances and the previous year's
  Annual leave they accumulated; and uploads it. Every row is checked as «Completar ficha» checks a record, plus an
  account or RUT repeated from an earlier row and a Balance outside 0 to what its year grants by today, and the
  preview lists the accepted and the refused rows with their reason. Only «Guardar» writes: each accepted record, its
  year's grants and one «Carga inicial» Movement per typed Balance they do not already give, the previous year's in
  that period, which `days.periods` lists. API v1: `GET initial-load/template`, `POST initial-load/preview` and
  `POST initial-load`; a Movement's `kind` adds `initialLoad`.
- The Record sheet and the restricted folder (#20). After each API v1 call that is neither a GET nor refused, and
  after each Movement written, a queued background job rewrites «Planilla de respaldo.xlsx» with the sheets Saldos
  (the Initial load's columns), Solicitudes (a Sick leave as «Ausente», its dates alone), Movimientos and Totales
  (this year's and this month's) in the team folder at «Unidades/Recursos Humanos», which the suite's Provisionador
  creates. The app gives that folder to HR's cargo group, with every permission, and to the Overview groups, read-only,
  and to no one else, on each rewrite and on each Overview-group pick. «Ajustes › Planilla de respaldo» takes a
  corrected copy back through the Initial load's checked upload: a record's row must keep its record's columns, each
  Balance it changes is previewed, and only «Guardar» writes it as one correction. API v1:
  `POST record-sheet/preview` and `POST record-sheet`.
- The Year close (#16). On 1 January a background job closes the year before: the unused days of Administrative
  days, Training and a Local leave type that lapses lapse; Annual leave lapses unless the person's Accumulation of
  that year is Registered, and never more than two periods are kept, so an older one lapses; the days a person's
  Requests in flight of that year hold are kept too; a kept period gets its carry-over line on 1 January; then the new
  year's grants are written. A Closed year takes no Movement: a grant dated in it is not written, and any other
  Movement dated in it, such as a use or a holiday return, is written as a «Corrección de <año>» Movement in the next
  year, in its own period when the close kept that period. A holiday return goes to the periods the registration
  took the days from. Next year's Available adds the carried days, and registering
  takes them first. An Accumulation asked while an earlier period is open warns that the oldest lapses. On
  2 November, 1 December and 21 December each person whose days would lapse gets a notification naming them.
  `occ recursos_humanos:year-close` and `occ recursos_humanos:lapse-warnings` run either for a given `--date`, once.
  API v1: `GET requests/accumulation/preview` adds `warnings`; a Movement's `kind` adds `yearClose`.
- Corrections and the Recount (#18). In a person's sidebar, HR corrects a Balance with a required reason
  («Corregir saldo»), as a correction Movement; one for a Closed year is written in the current year as
  «Corrección de <año>». «Corregir fecha de ingreso» and «Cambiar régimen» first show the Recount of the person's
  grants, year by year, and confirming writes each difference with HR's reason, without notifications, a Closed
  year's in the current year as «Corrección de <año>»; the record's trail keeps the corrected start date and its
  reason. Approving a Request above Available is refused, and «Por decidir» says «Pide más de lo disponible en
  <año>.». API v1: `POST people/{rut}/corrections`, `GET people/{rut}/start-date/recount`,
  `POST people/{rut}/start-date` and `GET people/{rut}/regimes/recount`; `POST people/{rut}/regimes` writes its
  Recount; a Movement's `kind` adds `correction`, and a trail step adds `startDate`.
- The Receipt (#21). Registering a Request, the Director's with its outside document too, renders its Receipt PDF:
  the establishment, the person's legal name, RUT and cargo, the Leave type, the dates, the days counted and the days
  skipped, the Balance after, the full trail with each decision's capacity («como subrogante de», «(S)») and
  Delegation, «Ingresada por» and «Ingresada después» when they apply, the outside document, and lines for the
  signatures of the Funcionario/a, the Jefatura directa and the Director/a, in the suite's fonts. The Request sidebar's
  «Comprobante» downloads it for whoever reads the Request, and the restricted folder holds a copy as «Comprobante
  folio N.pdf». The operator sets the establishment's name in the app config key `establishment`. dompdf 3.1.6, with
  php-font-lib 1.0.2 and html5-php 2.12.0, ships under `lib/Vendor` with its namespace prefixed
  (`scripts/vendor-receipt.sh`). API v1: `GET requests/{id}/receipt`.
- The Absences calendar «Ausencias del personal» (#22) in Calendar, read-only, for the Jefaturas (`cat-jefaturas`),
  the Director and the Subdirector: one whole-day event per Registered absence, «Nombre – Ausente», a Sick leave like
  any other. It never counts as its reader's busy time. The cargo category group `cat-jefaturas` joins the dev
  instance's groups.
- Events and the audit log (#23). Each change of a Request's state is a typed Nextcloud event that the webhooks app
  forwards to outside systems: `RequestSubmitted`, `RequestDecided`, `RequestAcknowledged`, `RequestWithdrawn`,
  `RequestCancellationAsked`, `RequestCancellationConfirmed`, `RequestCancellationNotConfirmed`, `RequestRegistered`,
  `RequestCancellationRegistered` and `RequestRecounted`, under `OCA\RecursosHumanos\Events`, each carrying the
  Request's id, the person's RUT, its kind, Leave type, dates, days, state and Cancellation; a Sick leave's carries
  «Ausente» and its dates, with no type and no days. Each Movement written is a `MovementWritten` event with its id,
  RUT, Leave type, period, date, kind, quantity and Request. Each decision, registration, correction, Recount,
  Stand-in, Delegation, Jefatura and settings change (Overview groups, Public holidays, Local leave types) writes one
  line to Nextcloud's audit log, with ids and never a name, a RUT or a reason. The dev compose gains a webhook sink
  for the seam suite.

- The Recount a late Rule version offers (#47; ADR 0002). An app update that loads a Rule version dated on or before
  today offers HR, in «Ajustes › Normativa», the Recount from that date: each grant, service rise and Registered Request
  dated on or after it, outside the Closed years, counted again, by person, year and Leave type. A version loaded while
  the offer is open joins it, from the earliest date; one loaded after it is settled opens a new offer from its own
  date. HR confirms it with a reason, which writes each difference as a correction Movement and notifies nobody, or
  dismisses it with a reason, which writes nothing; both stay in its history. Late versions that change no Balance, such
  as those an install loads, open no offer. Every HR officer gets one notification when an offer opens, and a banner in
  «Recursos Humanos» while it is open. API v1: `GET recount-offers`, `GET recount-offers/{id}/recount`,
  `POST recount-offers/{id}/confirmation` and `POST recount-offers/{id}/dismissal`.

### Fixed

- The Record sheet's rewrite reads the HR officers as they are when it runs, so a background-job worker that runs for
  long writes the sheet after the first HR officer by account leaves HR (#61).
- «Nueva solicitud»'s calendar takes the chosen Leave type's unit before the first count, so a días corridos type opens
  a year without a Public holiday list (#10).
