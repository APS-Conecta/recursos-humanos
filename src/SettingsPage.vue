<template>
	<div class="rh-page">
		<h2>Ajustes</h2>
		<NcNoteCard v-if="setupFailed" type="error">
			No se pudo cargar la puesta en marcha. Recarga la página.
		</NcNoteCard>
		<section v-else-if="setupLines.length">
			<h3>Puesta en marcha</h3>
			<p class="rh-hint">
				Lo que todavía impide pedir días.
			</p>
			<NcNoteCard v-for="line in setupLines" :key="line" type="warning">
				{{ line }}
			</NcNoteCard>
		</section>
		<OverviewGroupsSection v-if="roles.administrator" />
		<section v-if="roles.hrOfficer">
			<h3>Normativa</h3>
			<p class="rh-hint">
				Las reglas con que la app cuenta los días, con su versión, desde cuándo rigen y su base. Las de la ley llegan solo con las actualizaciones de la aplicación; las de cada permiso local, con los cambios de «Permisos locales».
			</p>
			<RecountOfferSection @settled="$emit('settled')" />
			<Spinner v-if="state === 'loading'" label="Cargando la normativa…" />
			<NcNoteCard v-else-if="state === 'failed'" type="error">
				No se pudo cargar la normativa. Recarga la página.
			</NcNoteCard>
			<ul v-else class="rh-rules">
				<li v-for="rule in rules" :key="`${rule.rule}/${rule.version}`" class="rh-rule">
					<NcIconSvgWrapper :path="mdiScaleBalance" />
					<div>
						<div class="rh-rule__title">
							<strong>{{ rule.title }}</strong>
							<span class="rh-hint">versión {{ rule.version }}</span>
							<NcChip v-if="rule.establishmentRule" text="Regla del establecimiento" noClose />
						</div>
						<div>{{ rule.summary }}</div>
						<div class="rh-hint">
							{{ rule.basis }} · vigente desde el {{ longDay(rule.from) }}
						</div>
					</div>
				</li>
			</ul>
		</section>
		<section v-if="roles.hrOfficer">
			<h3>Permisos locales</h3>
			<p class="rh-hint">
				Los permisos propios del establecimiento. Al agregar uno, el personal del Estatuto APS recibe de inmediato sus días u horas del año. Cambiar los días por año crea una versión con su fecha de vigencia: lo ya concedido y contado no cambia.
			</p>
			<Spinner v-if="localState === 'loading'" label="Cargando los permisos locales…" />
			<NcNoteCard v-else-if="localState === 'failed'" type="error">
				No se pudieron cargar los permisos locales. Recarga la página.
			</NcNoteCard>
			<template v-else>
				<ul class="rh-rules">
					<li v-for="type in localTypes" :key="type.id" class="rh-rule">
						<NcIconSvgWrapper :path="mdiCalendarAccountOutline" />
						<div>
							<div class="rh-rule__title">
								<strong>{{ type.name }}</strong>
								<NcChip v-if="!type.needsApproval" text="Sin aprobación" noClose />
							</div>
							<div>{{ localTerms(type) }}</div>
							<div class="rh-hint">
								{{ versionsText(type) }}
							</div>
							<form v-if="changes[type.id]" class="rh-delegation" @submit.prevent="change(type)">
								<NcTextField
									v-model="changes[type.id].perYear"
									:label="type.measure === 'hours' ? 'Horas por año' : 'Días por año'"
									type="number"
									min="0.5"
									step="0.5" />
								<NcDateTimePickerNative
									:id="`rh-local-from-${type.id}`"
									label="Vigente desde"
									type="date"
									:modelValue="asDate(changes[type.id].from)"
									@update:modelValue="changes[type.id].from = asDay($event)" />
								<p v-if="changes[type.id].error" class="rh-error">
									{{ changes[type.id].error }}
								</p>
								<div class="rh-actions">
									<NcButton variant="tertiary" @click="delete changes[type.id]">
										Cancelar
									</NcButton>
									<BusyButton
										variant="primary"
										type="submit"
										:busy="saving === `version/${type.id}`"
										:disabled="saving !== ''">
										Guardar versión
									</BusyButton>
								</div>
							</form>
							<NcButton v-else variant="tertiary" @click="startChange(type)">
								Cambiar días por año
							</NcButton>
						</div>
					</li>
				</ul>
				<form class="rh-delegation" @submit.prevent="add">
					<NcTextField v-model="draft.name" label="Nombre" />
					<NcSelect
						v-model="draft.measure"
						inputLabel="Se cuenta en"
						:options="[{ id: 'days', label: 'Días' }, { id: 'hours', label: 'Horas' }]"
						:reduce="(option) => option.id"
						:clearable="false" />
					<NcSelect
						v-model="draft.unit"
						inputLabel="Días que toma"
						:options="[{ id: 'habiles', label: 'Días hábiles' }, { id: 'corridos', label: 'Días corridos' }]"
						:reduce="(option) => option.id"
						:clearable="false" />
					<NcTextField
						v-model="draft.perYear"
						:label="draft.measure === 'hours' ? 'Horas por año' : 'Días por año'"
						type="number"
						min="0.5"
						step="0.5" />
					<NcCheckboxRadioSwitch v-model="draft.halfDays" type="switch" :disabled="draft.measure === 'hours'">
						Se puede tomar por medios días
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-model="draft.lapses" type="switch">
						Lo no usado caduca al cierre del año
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-model="draft.needsApproval" type="switch">
						Requiere aprobación de la jefatura
					</NcCheckboxRadioSwitch>
					<p v-if="addError" class="rh-error">
						{{ addError }}
					</p>
					<div>
						<BusyButton
							variant="primary"
							type="submit"
							:busy="saving === 'type'"
							:disabled="saving !== ''">
							Agregar permiso local
						</BusyButton>
					</div>
				</form>
			</template>
		</section>
		<section v-if="roles.hrOfficer">
			<h3>Días feriados</h3>
			<p class="rh-hint">
				Los días feriados nacionales, regionales y locales, que nunca son días hábiles. Al agregar o quitar uno, la app recalcula de inmediato las solicitudes que lo cubren: si ya estaban registradas, el día vuelve al saldo con un movimiento, y la persona y Recursos Humanos reciben un aviso.
			</p>
			<NcSelect
				v-model="holidayYear"
				class="rh-holidays__year"
				inputLabel="Año"
				:options="holidayYears"
				:clearable="false"
				@update:modelValue="loadHolidays" />
			<Spinner v-if="holidayState === 'loading'" label="Cargando los días feriados…" />
			<NcNoteCard v-else-if="holidayState === 'missing'" type="info">
				Todavía no está la lista de días feriados de {{ holidayYear }}: llega con una actualización de la aplicación o con la revisión en línea.
			</NcNoteCard>
			<NcNoteCard v-else-if="holidayState === 'failed'" type="error">
				No se pudieron cargar los días feriados. Recarga la página.
			</NcNoteCard>
			<template v-else>
				<p class="rh-hint">
					Lista nacional incluida en la aplicación · {{ refresh.checkedOn ? `revisada en línea el ${longDay(refresh.checkedOn)}` : 'aún sin revisar en línea' }}
				</p>
				<NcNoteCard v-if="refresh.failedOn" type="warning">
					La revisión en línea del {{ longDay(refresh.failedOn) }} falló: la app sigue con la lista anterior y vuelve a intentarlo en su próxima revisión.
				</NcNoteCard>
				<ul class="rh-rules">
					<li v-for="holiday in holidays" :key="holiday.date" class="rh-rule">
						<NcIconSvgWrapper :path="mdiBeach" />
						<div>
							<div class="rh-rule__title">
								<strong>{{ longDay(holiday.date) }}</strong>
								<span>{{ holiday.name }}</span>
								<NcChip v-if="holiday.scope !== 'national'" :text="holiday.scope === 'regional' ? 'Regional' : 'Local'" noClose />
							</div>
							<BusyButton
								v-if="holiday.source === 'hr'"
								variant="tertiary"
								:busy="saving === `holiday/${holiday.id}`"
								:disabled="saving !== ''"
								@click="removeHoliday(holiday)">
								Quitar
							</BusyButton>
						</div>
					</li>
				</ul>
				<form class="rh-delegation" @submit.prevent="addHoliday">
					<NcDateTimePickerNative
						id="rh-holiday-date"
						label="Día"
						type="date"
						:modelValue="asDate(holidayDraft.date)"
						@update:modelValue="holidayDraft.date = asDay($event)" />
					<NcTextField v-model="holidayDraft.name" label="Nombre" />
					<NcSelect
						v-model="holidayDraft.scope"
						inputLabel="Alcance"
						:options="[{ id: 'regional', label: 'Regional' }, { id: 'local', label: 'Local' }]"
						:reduce="(option) => option.id"
						:clearable="false" />
					<p v-if="holidayError" class="rh-error">
						{{ holidayError }}
					</p>
					<p v-if="recounted !== null" class="rh-hint">
						{{ recounted === 1 ? 'Se recalculó 1 solicitud.' : `Se recalcularon ${recounted} solicitudes.` }}
					</p>
					<div>
						<BusyButton
							variant="primary"
							type="submit"
							:busy="saving === 'holiday'"
							:disabled="saving !== ''">
							Agregar día feriado
						</BusyButton>
					</div>
				</form>
			</template>
		</section>
		<section v-if="roles.hrOfficer">
			<h3>Delegación</h3>
			<p class="rh-hint">
				El acto del Director/a que permite a las jefaturas directas decidir las solicitudes en su nombre. Aparece en cada aprobación y en el comprobante.
			</p>
			<Spinner v-if="delegationState === 'loading'" label="Cargando la delegación…" />
			<NcNoteCard v-else-if="delegationState === 'failed'" type="error">
				No se pudo cargar la delegación. Recarga la página.
			</NcNoteCard>
			<template v-else>
				<dl class="rh-record">
					<dt>Vigente</dt>
					<dd v-if="delegation">
						{{ delegationText(delegation) }}
						<span class="rh-hint">· registrada por {{ delegation.recordedBy.name }} el {{ stamp(delegation.recordedAt) }}</span>
					</dd>
					<dd v-else>
						Sin registrar: hasta que la registres, deciden el Director/a o, si falta, el Subdirector/a, no las jefaturas.
					</dd>
					<dt>Delega en</dt>
					<dd>La jefatura directa que Recursos Humanos asigna a cada persona. Sin jefatura, decide el Director/a.</dd>
				</dl>
				<form class="rh-delegation" @submit.prevent="record">
					<NcTextField v-model="number" label="N° de resolución" />
					<NcDateTimePickerNative
						id="rh-delegation-date"
						label="Fecha"
						type="date"
						:modelValue="asDate(date)"
						@update:modelValue="date = asDay($event)" />
					<p v-if="error" class="rh-error">
						{{ error }}
					</p>
					<div>
						<BusyButton
							variant="primary"
							type="submit"
							:busy="saving === 'delegation'"
							:disabled="saving !== ''">
							Guardar delegación
						</BusyButton>
					</div>
				</form>
			</template>
		</section>
		<InitialLoadSection
			v-if="roles.hrOfficer"
			title="Carga inicial"
			hint="Corrige de una vez, desde Excel, las fichas y los saldos de hoy. Descarga la planilla, que trae una fila por ficha con sus datos de hoy y, si la ficha no tiene jefatura, la que propone su sector o unidad; cambia lo que haya que corregir y súbela: la app te muestra cada fila que cambia, con su recálculo, y las rechazadas con su motivo. Nada se guarda hasta que pulses «Guardar»."
			route="initial-load"
			template />
		<InitialLoadSection
			v-if="roles.hrOfficer"
			title="Planilla de respaldo"
			hint="La app reescribe la planilla de respaldo en la carpeta «Unidades/Recursos Humanos» después de cada cambio. La app le da la carpeta a Recursos Humanos y a los grupos con vista general, y cualquier otro grupo al que el Provisionador se la dio, como los cargos de la dirección, conserva su acceso. Si corriges datos o saldos en una copia, súbela aquí: la app te muestra cada fila que cambia, con su recálculo, y las rechazadas con su motivo. Nada se guarda hasta que pulses «Guardar»."
			route="record-sheet" />
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import BusyButton from './BusyButton.vue'
import InitialLoadSection from './InitialLoadSection.vue'
import OverviewGroupsSection from './OverviewGroupsSection.vue'
import RecountOfferSection from './RecountOfferSection.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { Spinner } from './aps/spinner.js'
import { asDate, asDay, longDay, number, quantityWord } from './days.js'
import { mdiBeach, mdiCalendarAccountOutline, mdiScaleBalance } from './icons.js'
import { stamp } from './people.js'
import { delegationText } from './requests.js'

/** A new Local leave type's fields before HR types them. */
const NEW_TYPE = { name: '', measure: 'days', unit: 'habiles', perYear: '', halfDays: false, lapses: false, needsApproval: true }

/** A new regional or local Public holiday's fields before HR types them. */
const NEW_HOLIDAY = { date: '', name: '', scope: 'local' }

const THIS_YEAR = new Date().getFullYear()

/**
 * «Ajustes» (recursos-humanos#5, #6, #11, #15, #17, #47, #120): at the top, for HR and administrators,
 * «Puesta en marcha», what still stops people from asking; for HR, «Normativa», the Rule versions the
 * app applies, read-only, and the Recount offers (RecountOfferSection);
 * «Permisos locales», where HR adds the establishment's own Leave types and
 * changes their days or hours per year by a dated version; «Días feriados», a year's Public
 * holidays, where HR adds and removes the regional and local ones and reads when the holiday
 * refresh last read the online list; and «Delegación», the Director's act HR records so that the
 * Jefaturas can decide. For a Nextcloud administrator, «Grupos con vista
 * general». The other sections arrive with their tickets.
 */
export default {
	name: 'SettingsPage',
	components: { BusyButton, NcButton, NcCheckboxRadioSwitch, NcChip, NcDateTimePickerNative, NcIconSvgWrapper, NcNoteCard, NcSelect, NcTextField, InitialLoadSection, OverviewGroupsSection, RecountOfferSection, Spinner },
	props: {
		/** The viewer's roles (GET me): an HR officer sees HR's sections, an administrator «Grupos con vista general». */
		roles: { type: Object, required: true },
	},

	emits: ['settled'],
	setup: () => ({ asDate, asDay, delegationText, holidayYears: [THIS_YEAR, THIS_YEAR + 1], longDay, mdiBeach, mdiCalendarAccountOutline, mdiScaleBalance, stamp }),
	data: () => ({
		/** The «Puesta en marcha» lines; none once nothing is missing. */
		setupLines: [],
		setupFailed: false,
		/** How many times the list was asked for; only the latest answer counts. */
		setupAsked: 0,
		state: 'loading',
		rules: [],
		delegationState: 'loading',
		/** The Delegation in force, null until HR records one. */
		delegation: null,
		/** The form's resolution number and date. */
		number: '',
		date: '',
		error: '',
		/** What is being saved, so that its button alone is busy, or ''. */
		saving: '',
		localState: 'loading',
		localTypes: [],
		/** The new Local leave type's form. */
		draft: { ...NEW_TYPE },
		addError: '',
		/** Each open form for a new version, by its Local leave type's id: days or hours per year, «vigente desde» and its refusal. */
		changes: {},
		holidayState: 'loading',
		holidayYear: THIS_YEAR,
		holidays: [],
		/** When the holiday refresh last read the online list, and the day it failed since. */
		refresh: { checkedOn: null, failedOn: null },
		holidayDraft: { ...NEW_HOLIDAY },
		holidayError: '',
		/** How many Requests the last change to the list recounted; null before one. */
		recounted: null,
	}),

	watch: {
		/** Opened at `#ajustes`, the page mounts before GET me answers: HR's sections load once the roles say HR officer. */
		'roles.hrOfficer': {
			immediate: true,
			handler(hrOfficer) {
				if (hrOfficer) {
					this.loadRules()
					this.loadLocalTypes()
					this.loadHolidays()
					this.loadDelegation()
				}
			},
		},
	},

	mounted() {
		// Only HR officers and administrators open this page.
		this.loadSetup()
	},

	beforeUnmount() {
		// Drops the answer still on its way.
		this.setupAsked++
	},

	methods: {
		async loadSetup() {
			const asked = ++this.setupAsked
			try {
				const { lines } = await ocsGet('settings/setup')
				if (asked === this.setupAsked) {
					this.setupLines = lines
					this.setupFailed = false
				}
			} catch {
				if (asked === this.setupAsked) {
					this.setupFailed = true
				}
			}
		},

		async loadRules() {
			try {
				this.rules = (await ocsGet('rules')).rules
				this.state = 'ready'
			} catch {
				this.state = 'failed'
			}
		},

		async loadLocalTypes() {
			try {
				this.localTypes = (await ocsGet('local-leave-types')).localLeaveTypes
				this.localState = 'ready'
			} catch {
				this.localState = 'failed'
			}
		},

		/**
		 * A Local leave type's terms in a line: «2 días hábiles por año · con medios días · caduca al cierre del año».
		 *
		 * @param type
		 */
		localTerms(type) {
			return [`${number(type.perYear)} ${quantityWord(type.perYear, type.unit, type.measure)} por año`, type.measure === 'hours' && (type.unit === 'habiles' ? 'en días hábiles' : 'en días corridos'), type.halfDays && 'con medios días', type.lapses && 'caduca al cierre del año'].filter(Boolean).join(' · ')
		},

		/**
		 * Its versions in a line: «versión 1: 2 desde el 29 nov 2026 · versión 2: 4 desde el 1 ene 2027».
		 *
		 * @param type
		 */
		versionsText(type) {
			return type.versions.map((version) => `versión ${version.version}: ${number(version.perYear)} desde el ${longDay(version.from)}`).join(' · ')
		},

		async add() {
			this.saving = 'type'
			this.addError = ''
			try {
				const { localLeaveType } = await ocsPost('local-leave-types', { ...this.draft, perYear: Number(this.draft.perYear) })
				this.localTypes.push(localLeaveType)
				this.draft = { ...NEW_TYPE }
				this.loadRules()
			} catch (error) {
				this.addError = refusal(error) ?? 'No se pudo agregar el permiso. Inténtalo de nuevo.'
			} finally {
				this.saving = ''
			}
		},

		startChange(type) {
			this.changes[type.id] = { perYear: String(type.perYear), from: '', error: '' }
		},

		async change(type) {
			const form = this.changes[type.id]
			this.saving = `version/${type.id}`
			form.error = ''
			try {
				const { localLeaveType } = await ocsPost(`local-leave-types/${type.id}/versions`, { perYear: Number(form.perYear), from: form.from })
				this.localTypes = this.localTypes.map((known) => (known.id === type.id ? localLeaveType : known))
				// Not a form opened since for the same Local leave type.
				if (this.changes[type.id] === form) {
					delete this.changes[type.id]
				}
				this.loadRules()
			} catch (error) {
				form.error = refusal(error) ?? 'No se pudo guardar la versión. Inténtalo de nuevo.'
			} finally {
				this.saving = ''
			}
		},

		async loadHolidays() {
			this.holidayState = 'loading'
			try {
				({ holidays: this.holidays, refresh: this.refresh } = await ocsGet('holidays', { year: this.holidayYear }))
				this.holidayState = 'ready'
			} catch (error) {
				this.holidayState = error?.response?.status === 404 ? 'missing' : 'failed'
			}
		},

		async addHoliday() {
			this.saving = 'holiday'
			this.holidayError = ''
			try {
				this.recounted = (await ocsPost('holidays', this.holidayDraft)).recounted
				this.holidayDraft = { ...NEW_HOLIDAY }
				await this.loadHolidays()
			} catch (error) {
				this.holidayError = refusal(error) ?? 'No se pudo agregar el día feriado. Inténtalo de nuevo.'
			} finally {
				this.saving = ''
			}
		},

		async removeHoliday(holiday) {
			this.saving = `holiday/${holiday.id}`
			this.holidayError = ''
			try {
				this.recounted = (await ocsPost(`holidays/${holiday.id}/removal`)).recounted
				await this.loadHolidays()
			} catch (error) {
				this.holidayError = refusal(error) ?? 'No se pudo quitar el día feriado. Inténtalo de nuevo.'
			} finally {
				this.saving = ''
			}
		},

		async loadDelegation() {
			try {
				this.delegation = (await ocsGet('settings/delegation')).delegation
				this.delegationState = 'ready'
			} catch {
				this.delegationState = 'failed'
			}
		},

		async record() {
			this.saving = 'delegation'
			this.error = ''
			try {
				this.delegation = (await ocsPost('settings/delegation', { number: this.number, date: this.date })).delegation
				this.number = ''
				this.date = ''
				this.loadSetup()
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudo guardar la delegación. Inténtalo de nuevo.'
			} finally {
				this.saving = ''
			}
		},
	},
}
</script>

<style scoped>
.rh-holidays__year {
	max-width: 160px;
}

.rh-rules {
	max-width: 820px;
	margin: calc(var(--default-grid-baseline) * 3) 0;
	padding: 0;
	list-style: none;
}

.rh-rule {
	display: flex;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 3);
	padding-block: calc(var(--default-grid-baseline) * 3);
	border-bottom: 1px solid var(--color-border);
}

.rh-rule__title {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.rh-actions {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
}

.rh-delegation {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	max-width: 420px;
	margin-block: calc(var(--default-grid-baseline) * 3);
}
</style>
