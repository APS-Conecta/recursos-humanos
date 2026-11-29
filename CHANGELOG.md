# Changelog

All notable changes to `APS-Conecta/recursos-humanos` are recorded here.

Format: [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/).
Versioning: [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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
- Half days, 31 December, the 10-day block and Accumulation (#9). An Administrative day is asked whole or as a half
  day, morning or afternoon, which counts 0,5 and counts no day on a weekend or a Public holiday (Rule version
  «Medio día»). A Request across 31 December takes each day from its own year: next year's Balance is what its Year
  close will grant, and registering writes one «Uso» Movement per year. A split Annual leave that leaves no room for
  a part of at least 10 días hábiles in its year shows a warning, in the form and to the Jefatura, and never refuses
  (Rule version «Feriado legal: un bloque de al menos 10 días»). «Pedir acumulación del feriado legal» asks to carry
  this year's unused Annual leave into the next year: once a year, decided and registered like any Request, taking
  no days; it warns when it would keep more than two periods, so the oldest lapses (Rule version «Feriado legal:
  acumulación»). Last year's Annual leave that still holds days is the accumulated period: «Mis días» shows it apart,
  this year's Available adds it, and registering takes this year's Annual leave off it first. The form shows a
  Saldo / Disponible / Pides / Queda table per year. API v1: `GET requests/accumulation/preview` and
  `POST requests/accumulation`; `GET requests/preview` and `POST requests` take `half`; the preview adds `warnings`;
  a Request adds `kind`, `half` and `warnings`; each Available line adds `accumulated`; a Balance adds `period`, and
  `GET me` and `GET people/{rut}` add `days.periods`, the Balance of every open period.
