# «Recursos Humanos»

Aplicación de Nextcloud 34 para APS Conecta Gestión: el registro oficial del establecimiento para el feriado legal, los
días administrativos y los demás permisos de su personal, según la Ley 19.378.

## Qué es

Cada persona pide sus días y ve su saldo y lo disponible. Su jefatura directa decide por delegación del Director/a, y
Recursos Humanos registra: solo entonces cambia el saldo, con un movimiento fechado que nunca se borra. La app mantiene
una planilla de respaldo en Excel, un comprobante en PDF por cada permiso registrado y una API versionada (v1) para que
otras aplicaciones se conecten. La interfaz está en español; todo lo demás, en inglés. Licencia AGPL-3.0-or-later.

**Estado:** en construcción. Recursos Humanos completa las fichas en «Personal»; con la ficha completa, «Mis días»
muestra los saldos del año (feriado legal, días administrativos y capacitación), cada uno la suma de sus movimientos.
«Nueva solicitud» cuenta los días hábiles con los días feriados nacionales, regionales y locales, también medios días
de los permisos que los admiten (`Requests::half`) y solicitudes que cruzan el 31 de diciembre, cada día de su año
(`Requests::takes`), avisa cuando el feriado legal queda sin un bloque de 10 días (`Requests::blockWarnings`), pide la
acumulación del feriado legal (`Requests::askAccumulation`) y envía la solicitud a quien la decide;
Recursos Humanos registra las aprobadas en «Por registrar», y solo entonces cambia el saldo. Antes de la decisión, la
persona puede desistir de su solicitud (`Requests::withdraw`); antes de su primer día, pedir la anulación de una
aprobada (`Requests::askCancellation`), que confirma quien la decide y registra Recursos Humanos
(`Requests::registerCancellation`), devolviendo los días con un movimiento de anulación si ya estaba registrada.
También se piden capacitación, sin goce de remuneraciones (hasta 90 días corridos en el año), matrimonio o unión
civil, fallecimiento según el parentesco y nacimiento (`Requests::ask`); en los de días fijos, la app calcula el último
día. Recursos Humanos, o la jefatura directa de la persona, ingresa la solicitud en su nombre, y la que empieza en días
ya pasados queda «Ingresada después». Recursos Humanos asigna la jefatura directa (`People::assignJefatura`) y nombra
quien la subroga por un rango de fechas (`People::nameStandIn`); una jefatura ausente pasa al Director/a, y un
Director/a ausente al Subdirector/a «(S)» (`Deciders::of`). Las solicitudes del Director/a se deciden fuera de la app,
y Recursos Humanos las registra con el número y la fecha del documento externo (`Requests::registerOutside`).
En «Mi equipo», la jefatura, o quien la subroga mientras corre su rango, ve a sus personas con el saldo y el disponible
del año, sus solicitudes por decidir y sus próximas ausencias (`People::team`), y abre la ficha de cada una con sus
movimientos (`People::one`); en «Por decidir», cada solicitud lista a quienes del equipo están ausentes en esas fechas
(`Requests::toDecide`), con la licencia médica como «Ausente».
Las jefaturas (`cat-jefaturas`), el Director/a y el Subdirector/a ven en Calendario el calendario de solo lectura
«Ausencias del personal» (`Access::opensAbsencesCalendar`): un evento de día completo por cada ausencia registrada,
«Nombre – Ausente», también la licencia médica, que no los marca como ocupados (`AbsenceEvents::search`,
`AbsencesCalendar`).
Un administrador de Nextcloud elige los grupos con vista general en «Ajustes» (`Access::pickOverviewGroups`); sus
integrantes leen, como Recursos Humanos, las fichas y las solicitudes de todas las personas sin cambiar nada
(`Access::readsEveryone`). «Personal» muestra los años de servicio, el saldo y el disponible del año de cada persona
(`People::listFor`) y los totales de días por tipo de permiso del mes o del año, por jefatura (`Requests::totals`).
«Mis días» lista los movimientos de la persona (`People::mine`).
Para empezar, Recursos Humanos descarga en «Ajustes › Carga inicial» la planilla Excel de las cuentas sin ficha
(`InitialLoad::template`), la completa con las fichas y los saldos del día, también el del feriado legal que la persona
acumuló del año anterior, y la sube: la app revisa cada fila y muestra las aceptadas y las rechazadas con su motivo sin
guardar nada (`InitialLoad::preview`), y solo «Guardar» escribe cada ficha aceptada con un movimiento «Carga inicial»
por cada saldo distinto de lo que su año le concede (`InitialLoad::apply`). El feriado legal del año anterior queda en
su propio período, que la ficha muestra aparte (`Ledger::open`).
Después de cada cambio, la app reescribe la planilla de respaldo «Planilla de respaldo.xlsx», con las hojas Saldos,
Solicitudes, Movimientos y Totales, en la carpeta de grupo que el Provisionador crea en «Unidades/Recursos Humanos»
(`RecordSheet::rewrite`, por el trabajo en segundo plano `RecordSheetRewrite`, que encolan cada llamada a la API v1 que
no es un GET ni un rechazo y cada movimiento escrito). Saldos tiene las columnas de la carga inicial, y la licencia
médica figura en Solicitudes como «Ausente», solo con sus fechas. La app da la carpeta al grupo de cargo de Recursos
Humanos, con todos los permisos, y a los grupos con vista general, solo para leer, al reescribir la planilla y cada vez
que un administrador cambia los grupos con vista general, y se la quita al grupo que el administrador saca de ellos
(`TeamFolder::keepGroups`, con el FolderManager de la app Carpetas de equipo, pues Nextcloud 34 no ofrece una interfaz
pública para ellas); el acceso de cualquier otro grupo, como el que el Provisionador da a los cargos de la dirección,
queda como estaba. Una copia
corregida vuelve en «Ajustes › Planilla de respaldo» por la misma revisión de la carga inicial (`InitialLoad::preview`
e `InitialLoad::apply` sobre la hoja Saldos): una fila de una ficha debe conservar sus datos, cada saldo que cambia se
muestra antes de guardar y «Guardar», con la ficha bloqueada, lo revisa de nuevo y escribe lo que difiere del saldo de
ese momento como una corrección (`People::correctBalanceTo`); una fila sin cambios queda fuera.
Al registrar una solicitud, también la del Director/a con su documento externo, la app genera su comprobante en PDF
(`Receipts::file`, desde `Requests::register` y `Requests::registerOutside`): el establecimiento, el nombre legal, el
RUT y el cargo de la persona, el tipo de permiso, las fechas, los días contados y los que no se cuentan, el saldo
después del registro, el recorrido completo con la calidad en que decidió cada persona y la delegación, «Ingresada
por» e «Ingresada después» cuando corresponden, el documento externo y las líneas para las firmas del Funcionario/a,
la jefatura directa y el Director/a, con las fuentes de la suite. «Comprobante», en la solicitud, lo descarga para
quien la lee (`Requests::receipt`), y la carpeta restringida guarda una copia «Comprobante folio N.pdf»
(`TeamFolder::write`). El nombre del establecimiento va en la clave `establishment` de la configuración de la app: el
Provisionador de la suite la fija con el nombre corto del establecimiento al instalar y en cada actualización (su paso
«Establecimiento en las aplicaciones», `aps/provisionador/steps/establishment.py` en gestion-aio), y en un servidor
instalado de otro modo la fija el operador (`occ config:app:set recursos_humanos establishment --value "…"`).
Recursos Humanos agrega y quita los días feriados regionales y locales en «Ajustes › Días feriados»
(`PublicHolidays::add`, `PublicHolidays::remove`), y la revisión en línea suma a la lista nacional los días que se
anuncian tarde (`PublicHolidays::refresh`, por el trabajo en segundo plano `HolidayRefresh` o por
`occ recursos_humanos:holidays`). Cada cambio recalcula de inmediato las solicitudes que cubren el día
(`Requests::recount`), salvo las licencias médicas, las de horas, las de días ajustados por Recursos Humanos y las ya
terminadas (`Requests::recounts`). Si una de ellas ya estaba registrada y su tipo de permiso lleva saldo, el día vuelve
con un movimiento al período del que lo descontó su registro, o se descuenta de nuevo cuando se quita un día feriado.
El 1 de enero, el trabajo en segundo plano `YearClose` hace el cierre del año anterior (`YearClose::close`): vencen los
días administrativos, la capacitación y los permisos locales que caducan sin usar, y el feriado legal, salvo que la
persona tenga registrada la acumulación de ese año; nunca quedan más de dos períodos, así que uno más antiguo vence.
Los días que retienen las solicitudes en curso de ese año pasan al año nuevo en su propio período, y su registro los
descuenta de ahí (`YearClose::lines`, `Ledger::write`).
El período que se guarda sigue aparte en el año nuevo, su disponible lo suma y cada registro lo descuenta primero
(`Requests::register`). Un año cerrado no recibe movimientos: lo que cae en él se escribe como «Corrección de <año>» en
el año siguiente, en su propio período si el cierre lo guardó (`Ledger::write`). El 2 de noviembre, el 1 y el 21 de diciembre, cada persona con días que vencerían
recibe un aviso con ellos (`YearClose::warn`). `occ recursos_humanos:year-close` y `occ recursos_humanos:lapse-warnings`
los corren para una `--date` dada, una sola vez.
Recursos Humanos corrige un saldo con un motivo obligatorio, como un movimiento de corrección nuevo
(`People::correctBalance`). Al corregir la fecha de ingreso (`People::correctStartDate`) o cambiar el régimen
(`People::changeRegime`), primero ve el recálculo de las concesiones año a año sin que nada se escriba
(`People::startDateRecount`, `People::regimeRecount`, `Recount::differences`); al confirmar, cada diferencia queda como
un movimiento con su motivo, sin notificar a nadie, y la de un año cerrado se escribe en el año en curso como
«Corrección de <año>» (`Recount::apply`). Una solicitud que pide más de lo disponible después de una corrección no se
aprueba, y «Por decidir» lo dice (`Requests::approve`).
Cada cambio de estado de una solicitud (enviada, decidida, conocida, desistida, anulación pedida, confirmada o no
confirmada, registrada, anulación registrada y recalculada) y cada movimiento escrito es un evento de Nextcloud que la
app de webhooks reenvía a otros sistemas (`Events::request`, `Events::movement`): lleva los identificadores, el RUT, el
tipo de permiso, las fechas, los días y el estado, y la licencia médica va como «Ausente», solo con sus fechas. Cada
decisión, registro, corrección, recálculo, jefatura asignada, subrogante, delegación y cambio de ajustes deja una línea
en el registro de auditoría de Nextcloud, solo con identificadores (`Audit::log`).
La especificación es [#1](https://github.com/APS-Conecta/recursos-humanos/issues/1), y el trabajo pendiente está en sus
subtareas. La primera versión trae los permisos; las calificaciones y la carrera funcionaria vienen después.

## Documentos

- [`CONTEXT.md`](CONTEXT.md): el vocabulario (solicitud, saldo, disponible, movimiento, jefatura, subrogante), en
  inglés con su nombre en español.
- [`docs/adr/`](docs/adr/): las decisiones.
- [`docs/research/aps-hr-law.md`](docs/research/aps-hr-law.md): las reglas de la Ley 19.378 y sus fuentes.
- [`openapi.json`](openapi.json): la API OCS, generada por `make openapi` desde el controlador, nunca a mano.
- [`CHANGELOG.md`](CHANGELOG.md): qué cambió y cuándo.
- La maqueta aprobada está enlazada desde la especificación.

## Desarrollo

El arnés es el de «IA», que es el de Estadística. Con Docker, Node 24, `make` y
[aps-common](https://github.com/APS-Conecta/aps-common) clonado junto a este repositorio:

- `npm ci && npm run build`: el paquete de `js/`, que no se versiona.
- `make aps-drift`: prueba que las copias de aps-common (`vendor/aps/common/src`, `src/aps`) son iguales al paquete.
- `make test`: las compuertas estáticas, en un contenedor PHP sin Nextcloud, después de `make style`.
- `make style`: un estilo de código por lenguaje, el de su herramienta estándar (ESLint de Nextcloud, su estándar de
  PHP con php-cs-fixer y ShellCheck); `make format` escribe lo que esas herramientas corrigen. El tema lo comprueba el
  chequeo de estilo compartido de la organización (`style` en `.github/workflows/ci.yml`).
- `make deps && make instance-up`: una instancia desechable de Nextcloud 34 con PostgreSQL 18 en
  http://localhost:8094 (admin / admin), con los grupos de cargo y la categoría `cat-jefaturas` que crea la suite, la
  app Carpetas de equipo, el registro de auditoría (`instance-up` en el `Makefile`), un trabajador que corre la
  reescritura de la planilla de respaldo (`WORKER` en el `Makefile`) y un receptor de webhooks para la batería (`sink`
  en `compose.dev.yaml`).
- `make test-seam`: la batería que ve la app como la ve una persona o un operador: su API OCS, occ
  y el DAV que leen Archivos y Calendario de una persona. Tiene dos partes (`phpunit.seam.xml`), que CI corre a la vez,
  cada una en su instancia (`seam` en `.github/workflows/ci.yml`); `make test-seam PART=part-1` corre solo una. Antes deja
  que la batería escriba `seeds/rule-versions.json`, como lo traería una actualización (`test-seam` en el `Makefile`).
- `make openapi`: regenera `openapi.json`.
- `scripts/vendor-receipt.sh`: copia en `lib/Vendor`, con su espacio de nombres prefijado, dompdf y las bibliotecas
  con que lee HTML y fuentes, y las fuentes de la suite que usa el comprobante; el resultado se versiona, pues el
  paquete de la versión solo lleva lo que está en git.
- `make instance-clean`: borra la instancia y su base de datos.
- Una segunda instancia corre junto a la primera si cada `make` recibe otro proyecto y otro puerto, por ejemplo
  `make instance-up DEV_PROJECT=recursos-humanos-dev-b DEV_PORT=8095`.
