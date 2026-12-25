# «Recursos Humanos»

The establishment's official record of its staff's leave, ratings and career scores, kept under Ley 19.378. These terms
keep the meaning gestion-aio's `CONTEXT.md` gives them: Establishment, Person and Cargo.

## Language

**«Recursos Humanos»**:
The suite's own app where staff ask for leave and see their days, and where the establishment keeps the official
record of leave, ratings and career scores.
_Avoid_: RRHH app, portal del funcionario

**Record** (ficha):
A person's record for all of «Recursos Humanos», one per account, which keys it (ADR 0007): what the establishment
keeps about them, of which their days are the first part. Every enabled account has one, which the app makes with
default values for HR to correct. Its name is the account's name, kept once the account is deleted.
_Avoid_: legajo, expediente

**HR officer** (encargado/a de Recursos Humanos):
A person whose Cargo is Recursos Humanos; keeps the record and registers what was approved.
_Avoid_: admin, administrador

**Director** (Director/a):
The establishment's head, who holds the legal power to grant leave and may decide any Request.

**Delegation** (delegación):
The Director's standing act that lets the Jefaturas decide Requests on the Director's behalf.

**Jefatura** (jefatura directa):
The one person the HR officer sets, for each person, to decide that person's Requests; a person without one goes
to the Director, and so does everyone while no Delegation is recorded. For a person without one, the Initial load's
template proposes the one enabled admin of their only Team group (`team-<slug>`, one per sector or unidad, made by the
suite), never the person themselves; the HR officer keeps, changes or empties the proposal.
_Avoid_: jefe, supervisor, aprobador, superior

**Setup** (puesta en marcha):
The «Puesta en marcha» list at the top of «Ajustes» of what still stops people from asking: nobody is HR officer,
nobody is Director or no Delegation is recorded. HR officers and administrators read it.
_Avoid_: asistente, instalación

**Overview group** (grupo con vista general):
A group an administrator picks whose members see every person's days, Requests and Balances.
_Avoid_: admin group, supervisores

**Stand-in** (subrogante):
The person who decides in place of an absent Jefatura for a date range the HR officer sets; the Subdirector stands
in for the Director, marked «(S)».
_Avoid_: reemplazo (in Ley 19.378 it names a contract), suplente

### Leave

**Leave type** (tipo de permiso):
A kind of leave with its own days and rules: a Legal leave type comes with the app, a Local leave type is added by
the HR officer.
_Avoid_: categoría, motivo

**Legal leave type** (permiso legal):
A Leave type the law defines, with the law's days and rules: Annual leave, Administrative day, unpaid leave,
marriage or civil union, bereavement, birth, training, overtime compensation.

**Local leave type** (permiso local):
A Leave type the establishment grants on its own terms, such as a birthday day by agreement. It counts in days or
hours, and its terms are dated Rule versions the HR officer adds, never the app's updates.
_Avoid_: beneficio, permiso especial

**Years of service** (años de servicio):
The public-sector service recognized for a person, counted from their start date plus prior service; it sets their
Annual leave days.
_Avoid_: antigüedad (alone), bienios

**Regime** (régimen):
Whether a person, from a given date, is under the Estatuto APS (with Annual leave and Administrative days) or on
honorarios (without them).
_Avoid_: contrato, tipo de contrato, calidad jurídica

**Shift** (turno):
Whether the person works shifts, as their record says: their Annual leave is counted Monday to Friday, and the HR
officer may change the days counted before registering a Request (ADR 0005).

**Rule version** (versión de la norma):
One dated version of a legal rule, with its legal basis and the date it takes effect; it reaches establishments
through app updates, and each counted Request keeps the version it was counted with. A Local leave type's versions are
the one exception: the HR officer adds them.
_Avoid_: configuración, parámetro, política

**Recount** (recálculo):
Counting registered Requests again after a rule, a holiday or a person's data changed; it shows every difference
before it writes the correcting Movements, except a holiday's, which applies at once and notifies the person and HR.
_Avoid_: reproceso, recalcular todo

**Recount offer** (recálculo por normativa con fecha pasada):
The Recount an app update offers HR when a Rule version it loads is dated on or before that day and changes a
Balance: from that date, outside the Closed years; a version loaded late while one is open joins it. It is open
until HR settles it with a reason: confirmed writes its differences as correction Movements, dismissed writes
nothing.
_Avoid_: oferta de recálculo, reproceso normativo

**Movement** (movimiento):
One dated line that changes a Balance (a yearly grant, a use, a cancellation, a holiday return, an Initial load or a
correction), with who made it and why.
_Avoid_: transacción, ajuste, edición

**Record sheet** (planilla de respaldo):
The Excel copy of every Balance and Request that the app rewrites after each change, for review, printing and as the
fallback when the app is down.
_Avoid_: planilla (alone: in the suite it means the people spreadsheet), base de datos, export

**Initial load** (carga inicial):
The bulk correction of records: an Excel template with one row per record and its current values, which HR changes and
uploads. A record without a Jefatura comes with the one its Team group proposes, when it proposes one. Every changed row
is previewed with its Recount, and with the Jefatura before and after when the row changes it, before anything is saved;
each correction's reason is «Carga inicial», and each Balance HR types that differs from the result is one «Carga
inicial» Movement.
_Avoid_: importación, migración

**Request** (solicitud):
A person's ask for days or hours of one Leave type (hours for an hour-based Local leave type), which counts only after it is approved and then Registered.
_Avoid_: petición, formulario, ticket

**Written signature** (firma escrita):
The nombres and apellidos written on a Request by whoever enters it: the person, or the HR officer or Jefatura
entering it for them. The Request keeps it and its Receipt prints it; the app compares it with nothing.
_Avoid_: firma (alone), firma digital, firma electrónica

**Registered** (registrada):
The state of a Request the HR officer has entered in the official record; only then does it change a Balance.
_Avoid_: closed, finalizada, procesada

**Balance** (saldo):
The days or hours a person still has of one Leave type in its period (hours for an hour-based Local leave type), as the official record stands.
_Avoid_: cupo, contador

**Available** (disponible):
The Balance minus the days or hours of Requests still waiting or approved but not yet Registered; no Request may go above it.
_Avoid_: saldo libre, restante

**Closed year** (año cerrado):
A year after its Year close; nothing more is written in it, and any later correction of it is one Movement in the
current year.
_Avoid_: año bloqueado, histórico

**Reminder** (recordatorio):
The one notification of a Request that has waited 2 working days: to its decider while undecided, to the HR officers
while waiting to be Registered.
_Avoid_: alerta

**Withdraw** (desistir):
What a person does to a Request nobody has decided yet; it leaves no Movement.
_Avoid_: retirar (in the suite it means disabling an account), cancelar

**Cancellation** (anulación):
The undoing of an approved Request, confirmed by the Jefatura and Registered, which gives the days back.
_Avoid_: rechazo, reversa

**Accumulation** (acumulación):
A person's express Request to carry unused Annual leave into the next year, never beyond two periods.
_Avoid_: arrastre, traspaso

**Year close** (cierre de año):
The 1 January Movements the app writes on its own: the year's grants, and the unused days the law lets lapse.
_Avoid_: reset, reinicio

**Annual leave** (feriado legal):
The paid yearly leave of Ley 19.378 art. 18, counted in días hábiles.
_Avoid_: vacaciones, feriado (alone)

**Administrative day** (día administrativo):
One of the paid days for personal reasons of Ley 19.378 art. 17, taken whole or as a half day.
_Avoid_: permiso administrativo (in the UI), día libre

**Día hábil** / **día corrido**:
Kept in Spanish, as Jefatura is. A día hábil is a day that is not a Saturday, Sunday or Public holiday; días corridos
count every day of a range. Each Leave type counts in one of them (API values `habiles` and `corridos`; in code
`Unit::Habiles` and `Unit::Corridos`).
_Avoid_: días laborales, business days

**Public holiday** (día feriado):
A national, regional or local holiday, which is never a día hábil; the national ones come from an outside list, the
regional and local ones are added by the HR officer.
_Avoid_: feriado (alone: it also names Annual leave)

**Sick leave** (licencia médica):
A period a doctor's licence keeps a person away, which an HR officer records only by its dates, never by its
diagnosis; it does not suspend Annual leave (ADR 0005).
_Avoid_: licencia (alone), reposo

**Absence notice** (aviso de ausencia):
What a person on honorarios sends their Jefatura for the days they will be away: it keeps no Balance and nobody
decides it; the Jefatura acknowledges it.
_Avoid_: permiso a honorarios

**Receipt** (comprobante):
The printable PDF of a Registered Request, with its trail and lines for hand signatures, for the paper personnel
file.
_Avoid_: certificado, resolución

**Cartola de días**:
The printable PDF of a person's days in one year: each Leave type's Balance and Available, the year's Movements and
the day it is printed, without signature lines and filed nowhere. Whoever reads the record downloads it.
_Avoid_: certificado

**Absences calendar** («Ausencias del personal»):
The read-only calendar, open only to the Jefaturas and the Dirección, that shows each Registered absence as a name
and «Ausente», never its reason.
_Avoid_: calendario de vacaciones, agenda

**Out-of-office** («Ausente»):
Nextcloud's out-of-office that the app sets on a person's current or next absence: an approved or Registered Request,
a Sick leave or an acknowledged Absence notice, absences with only non-working days between them read as one. It
reads «Ausente hasta el …», never the reason, and names the Jefatura's Stand-in; one the person set is left alone.
_Avoid_: respuesta automática

### Ratings and career

**Rating** (calificación):
A person's yearly performance evaluation under Decreto 1889, which places them in one List.
_Avoid_: evaluación de desempeño, nota

**List** (lista):
The result of a Rating: Lista 1 Distinción, 2 Buena, 3 Condicional or 4 Eliminación.

**Career score** (puntaje de carrera funcionaria):
The points from experience and training that set a person's level within their category.
_Avoid_: puntaje (alone), score
