<template>
	<NcAppSidebar
		v-model:active="tab"
		:name="title"
		:subname="subname"
		@close="$emit('close')">
		<NcAppSidebarTab id="summary" name="Resumen" :order="0">
			<template #icon>
				<NcIconSvgWrapper :path="mdiCardAccountDetailsOutline" />
			</template>
			<div class="rh-sidebar">
				<NcLoadingIcon v-if="state === 'loading'" />
				<NcNoteCard v-else-if="state === 'failed'" type="error">
					No se pudo cargar la ficha. Recarga la página.
				</NcNoteCard>

				<form v-else-if="form === 'complete'" class="rh-form" @submit.prevent="complete">
					<NcDateTimePickerNative
						id="rh-start"
						:modelValue="asDate(draft.startDate)"
						type="date"
						label="Fecha de ingreso"
						@update:modelValue="draft.startDate = asDay($event)" />
					<NcTextField
						v-model="draft.priorMonths"
						type="number"
						min="0"
						label="Servicio público anterior (meses)" />
					<NcSelect
						v-model="draft.regime"
						inputLabel="Régimen"
						:options="regimes"
						:reduce="(option) => option.id"
						:clearable="false" />
					<NcDateTimePickerNative
						id="rh-regime-from"
						:modelValue="asDate(draft.regimeFrom || draft.startDate)"
						type="date"
						label="Régimen desde"
						@update:modelValue="draft.regimeFrom = asDay($event)" />
					<NcCheckboxRadioSwitch v-model="draft.shift" type="switch">
						{{ SHIFT_LABEL }}
					</NcCheckboxRadioSwitch>
					<NcSelect
						v-model="draft.jefatura"
						inputLabel="Jefatura directa"
						:placeholder="noJefatura"
						:options="jefaturas"
						:reduce="(option) => option.uid"
						label="name" />
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							Guardar
						</NcButton>
					</div>
				</form>

				<form v-else-if="form === 'regime'" class="rh-form" @submit.prevent="changeRegime">
					<NcSelect
						v-model="draft.regime"
						inputLabel="Nuevo régimen"
						:options="regimes"
						:reduce="(option) => option.id"
						:clearable="false" />
					<NcDateTimePickerNative
						id="rh-regime-change"
						:modelValue="asDate(draft.regimeFrom)"
						type="date"
						label="Desde"
						@update:modelValue="draft.regimeFrom = asDay($event)" />
					<NcTextArea
						v-model="draft.reason"
						label="Motivo (obligatorio)"
						placeholder="Por ejemplo: decreto de nombramiento N° 845."
						resize="vertical" />
					<RecountPreview v-if="recount" :lines="recount" />
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<p class="rh-hint">
						Es una línea nueva desde esa fecha; las anteriores quedan como están. Antes de guardar, ves el recálculo de sus saldos año a año.
					</p>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							{{ recount ? 'Confirmar' : 'Ver recálculo' }}
						</NcButton>
					</div>
				</form>

				<form v-else-if="form === 'startDate'" class="rh-form" @submit.prevent="correctStartDate">
					<NcDateTimePickerNative
						id="rh-start-date"
						:modelValue="asDate(draft.startDate)"
						type="date"
						label="Fecha de ingreso corregida"
						@update:modelValue="draft.startDate = asDay($event)" />
					<NcTextArea
						v-model="draft.reason"
						label="Motivo (obligatorio)"
						placeholder="Por ejemplo: certificado de relación de servicios."
						resize="vertical" />
					<RecountPreview v-if="recount" :lines="recount" />
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<p class="rh-hint">
						Antes de guardar, ves el recálculo de sus saldos año a año. Al confirmar, cada diferencia queda como un movimiento con tu motivo, sin notificar a nadie.
					</p>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							{{ recount ? 'Confirmar' : 'Ver recálculo' }}
						</NcButton>
					</div>
				</form>

				<form v-else-if="form === 'priorService'" class="rh-form" @submit.prevent="correctPriorService">
					<NcTextField
						v-model="draft.priorMonths"
						type="number"
						min="0"
						required
						label="Servicio público anterior corregido (meses)" />
					<NcTextArea
						v-model="draft.reason"
						label="Motivo (obligatorio)"
						placeholder="Por ejemplo: certificado de relación de servicios."
						resize="vertical" />
					<RecountPreview v-if="recount" :lines="recount" />
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<p class="rh-hint">
						Antes de guardar, ves el recálculo de sus saldos año a año. Al confirmar, cada diferencia queda como un movimiento con tu motivo, sin notificar a nadie.
					</p>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							{{ recount ? 'Confirmar' : 'Ver recálculo' }}
						</NcButton>
					</div>
				</form>

				<form v-else-if="form === 'correction'" class="rh-form" @submit.prevent="correctBalance">
					<NcSelect
						v-model="draft.leaveType"
						inputLabel="Tipo de permiso"
						:options="balanceTypes"
						:reduce="(option) => option.id"
						:clearable="false" />
					<NcTextField
						v-model="draft.period"
						type="number"
						label="Periodo (año)" />
					<NcTextField
						v-model="draft.days"
						type="number"
						step="0.5"
						label="Días u horas: positivo suma, negativo resta" />
					<NcTextArea
						v-model="draft.reason"
						label="Motivo (obligatorio)"
						placeholder="Por ejemplo: día tomado antes de la app, folio en papel 112."
						resize="vertical" />
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<p class="rh-hint">
						El saldo no se escribe encima: la corrección es un movimiento nuevo con tu motivo, sin notificar a nadie. La de un año cerrado se escribe en el año en curso como «Corrección de &lt;año&gt;».
					</p>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							Guardar
						</NcButton>
					</div>
				</form>

				<form v-else-if="form === 'jefatura'" class="rh-form" @submit.prevent="assignJefatura">
					<NcSelect
						v-model="draft.jefatura"
						inputLabel="Jefatura directa"
						:placeholder="noJefatura"
						:options="jefaturas"
						:reduce="(option) => option.uid"
						label="name" />
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<p class="rh-hint">
						Sus solicitudes por decidir pasan de inmediato a quien decide ahora.
					</p>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							Guardar
						</NcButton>
					</div>
				</form>

				<form v-else-if="form === 'shift'" class="rh-form" @submit.prevent="changeShift">
					<NcCheckboxRadioSwitch v-model="draft.shift" type="switch">
						{{ SHIFT_LABEL }}
					</NcCheckboxRadioSwitch>
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							Guardar
						</NcButton>
					</div>
				</form>

				<form v-else-if="form === 'standIn'" class="rh-form" @submit.prevent="nameStandIn">
					<NcSelect
						v-model="draft.standIn"
						inputLabel="Subrogante"
						placeholder="Elige quién la subroga"
						:options="jefaturas"
						:reduce="(option) => option.uid"
						label="name" />
					<NcDateTimePickerNative
						id="rh-stand-in-from"
						:modelValue="asDate(draft.from)"
						type="date"
						label="Desde"
						@update:modelValue="draft.from = asDay($event)" />
					<NcDateTimePickerNative
						id="rh-stand-in-to"
						:modelValue="asDate(draft.to)"
						:min="asDate(draft.from)"
						type="date"
						label="Hasta"
						@update:modelValue="draft.to = asDay($event)" />
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<p class="rh-hint">
						En esas fechas, las solicitudes de su equipo llegan a quien la subroga, que decide «como subrogante de» {{ entry.name }}. Le llega una notificación con las fechas.
					</p>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							Nombrar
						</NcButton>
					</div>
				</form>

				<form v-else-if="form === 'sickLeave'" class="rh-form" @submit.prevent="recordSickLeave">
					<NcDateTimePickerNative
						id="rh-sick-from"
						:modelValue="asDate(draft.from)"
						type="date"
						label="Desde"
						@update:modelValue="draft.from = asDay($event)" />
					<NcDateTimePickerNative
						id="rh-sick-to"
						:modelValue="asDate(draft.to)"
						:min="asDate(draft.from)"
						type="date"
						label="Hasta"
						@update:modelValue="draft.to = asDay($event)" />
					<WrittenSignature v-model:givenNames="draft.givenNames" v-model:surnames="draft.surnames" />
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<p class="rh-hint">
						Solo las fechas, sin diagnóstico ni documento. Queda registrada de inmediato y no descuenta de ningún saldo; fuera de la persona y de Recursos Humanos, todos ven «Ausente».
					</p>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							Registrar
						</NcButton>
					</div>
				</form>

				<form v-else-if="form === 'administrativeDays'" class="rh-form" @submit.prevent="setAdministrativeDays">
					<NcTextField
						v-model="draft.days"
						type="number"
						min="0"
						step="0.5"
						:label="`Días administrativos ${person.days.year}`" />
					<p class="rh-hint">
						Ingresó el {{ longDay(person.startDate) }}, a mitad de año: no hay un número por defecto. Recursos Humanos fija cuántos tiene en {{ person.days.year }}, en días enteros o medios días.
					</p>
					<NcNoteCard v-if="error" type="error">
						{{ error }}
					</NcNoteCard>
					<div class="rh-buttons">
						<NcButton variant="tertiary" @click="close">
							Volver
						</NcButton>
						<NcButton variant="primary" type="submit" :disabled="saving">
							Guardar
						</NcButton>
					</div>
				</form>

				<template v-else-if="person === null">
					<NcNoteCard type="warning" heading="Falta completar">
						Sin su ficha no puede pedir días: falta la fecha de ingreso, el servicio anterior, el régimen y la jefatura directa.
					</NcNoteCard>
					<div v-if="writes" class="rh-buttons">
						<NcButton variant="primary" @click="open('complete')">
							Completar ficha
						</NcButton>
					</div>
				</template>

				<template v-else>
					<template v-if="person.days.missing.includes('administrativeDays')">
						<NcNoteCard type="warning" heading="Falta completar">
							Ingresó el {{ longDay(person.startDate) }}, a mitad de año: Recursos Humanos fija cuántos días administrativos tiene en {{ person.days.year }}.
						</NcNoteCard>
						<div v-if="writes" class="rh-buttons">
							<NcButton variant="primary" @click="open('administrativeDays')">
								Completar ficha
							</NcButton>
						</div>
					</template>
					<dl class="rh-record">
						<dt>Nombre</dt>
						<dd>{{ person.name }}</dd>
						<dt>Cargo</dt>
						<dd>{{ cargo }}</dd>
						<dt>Régimen</dt>
						<dd>
							<div v-for="line in person.regimes" :key="line.from">
								{{ REGIMES[line.regime] }} <span class="rh-hint">desde el {{ longDay(line.from) }}</span>
							</div>
						</dd>
						<dt>Fecha de ingreso</dt>
						<dd>
							{{ longDay(person.startDate) }}
							<span v-if="person.priorMonths > 0" class="rh-hint">· más {{ serviceText(person.priorMonths) }} de servicio público anterior</span>
						</dd>
						<dt>Jefatura directa</dt>
						<dd>{{ entry.director ? 'Decisión externa' : person.jefatura ? person.jefatura.name : 'Sin jefatura: decide el Director/a' }}</dd>
						<template v-if="person.standIns.length > 0">
							<dt>Subrogantes</dt>
							<dd>
								<div v-for="named in person.standIns" :key="named.id">
									{{ named.standIn.name }} <span class="rh-hint">{{ rangeText(named) }}</span>
								</div>
							</dd>
						</template>
					</dl>
					<div v-if="writes" class="rh-buttons">
						<NcButton variant="secondary" @click="open('startDate')">
							Corregir fecha de ingreso
						</NcButton>
						<NcButton variant="secondary" @click="open('priorService')">
							Corregir servicio anterior
						</NcButton>
						<NcButton variant="secondary" @click="open('regime')">
							Cambiar régimen
						</NcButton>
						<NcButton variant="secondary" @click="open('correction')">
							Corregir saldo
						</NcButton>
						<NcButton v-if="!entry.director" variant="secondary" @click="open('jefatura')">
							Asignar jefatura
						</NcButton>
						<NcButton variant="secondary" @click="open('shift')">
							Cambiar turno
						</NcButton>
						<NcButton v-if="!entry.director" variant="secondary" @click="open('standIn')">
							Nombrar subrogante
						</NcButton>
						<NcButton variant="secondary" @click="open('sickLeave')">
							Registrar licencia médica
						</NcButton>
					</div>
					<NcNoteCard v-if="sickLeave" type="success">
						Licencia médica registrada: {{ rangeText(sickLeave) }}, {{ number(sickLeave.days) }} {{ daysWord(sickLeave.days, sickLeave.unit) }}.
						{{ sickLeave.trail[0].note }}
					</NcNoteCard>
					<CartolaDownload :person="person" />
					<h3>Recorrido de la ficha</h3>
					<ol class="rh-trail">
						<li v-for="(step, index) in person.trail" :key="index">
							<div>
								<strong>{{ stepText(step) }}</strong> · {{ step.actor.name }}
							</div>
							<div class="rh-hint">
								{{ stamp(step.at) }}
							</div>
							<div v-if="step.reason">
								{{ step.reason }}
							</div>
						</li>
					</ol>
				</template>
			</div>
		</NcAppSidebarTab>
		<NcAppSidebarTab
			v-if="person"
			id="movements"
			name="Movimientos"
			:order="1">
			<template #icon>
				<NcIconSvgWrapper :path="mdiHistory" />
			</template>
			<div class="rh-sidebar">
				<MovementList v-if="person.movements.length > 0" :movements="person.movements" />
				<p v-else class="rh-hint">
					Sin movimientos{{ person.regime === 'honorarios' ? ': a honorarios no hay saldos.' : '.' }}
				</p>
				<ul v-if="person.movements.length > 0" class="rh-totals">
					<li v-for="total in totals" :key="total.key">
						Saldo de {{ total.name }} {{ total.period }} = suma de sus movimientos: <strong class="rh-number">{{ number(total.balance) }}</strong>
					</li>
				</ul>
				<p class="rh-hint">
					Los saldos nunca se escriben encima: cada cambio es un movimiento con fecha, quién y por qué.
				</p>
			</div>
		</NcAppSidebarTab>
	</NcAppSidebar>
</template>

<script>
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcAppSidebarTab from '@nextcloud/vue/components/NcAppSidebarTab'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import CartolaDownload from './CartolaDownload.vue'
import MovementList from './MovementList.vue'
import RecountPreview from './RecountPreview.vue'
import WrittenSignature from './WrittenSignature.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { asDate, asDay, daysWord, longDay, number } from './days.js'
import { mdiCardAccountDetailsOutline, mdiHistory } from './icons.js'
import { serviceText } from './ledger.js'
import { cargoLine, REGIMES, stamp } from './people.js'
import { rangeText } from './requests.js'

const TITLES = {
	complete: 'Completar ficha',
	administrativeDays: 'Completar ficha',
	regime: 'Cambiar régimen',
	startDate: 'Corregir fecha de ingreso',
	priorService: 'Corregir servicio anterior',
	correction: 'Corregir saldo',
	jefatura: 'Asignar jefatura',
	standIn: 'Nombrar subrogante',
	sickLeave: 'Registrar licencia médica',
	shift: 'Cambiar turno',
}

/** The shift switch, in «Completar ficha» and «Cambiar turno». */
const SHIFT_LABEL = 'Trabaja en turnos: el feriado legal se cuenta de lunes a viernes'

/**
 * A person's sidebar in «Personal» (recursos-humanos#3, #5) and «Mi equipo» (#14): «Resumen»,
 * their record with its Regime lines, Stand-ins and trail and, in «Personal», HR's «Completar
 * ficha», «Cambiar régimen», «Asignar jefatura» and «Nombrar subrogante» (#13), «Cambiar turno» (#117),
 * «Registrar licencia médica» (#12), by its dates alone, «Corregir fecha de ingreso» and «Corregir
 * saldo» (#18) and «Corregir servicio anterior» (#116), where «Cambiar régimen» and the two
 * «Corregir» of the record's dates and service show the Recount before HR confirms; «Movimientos»,
 * their Ledger with each Balance as the sum of its Movements. A member of the Director's cargo group
 * has no Jefatura: «Decisión
 * externa».
 */
export default {
	name: 'PersonSidebar',
	components: { CartolaDownload, MovementList, RecountPreview, NcAppSidebar, NcAppSidebarTab, NcButton, NcCheckboxRadioSwitch, NcDateTimePickerNative, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcSelect, NcTextArea, NcTextField, WrittenSignature },

	props: {
		/** The person's entry in «Personal» or «Mi equipo». */
		entry: { type: Object, required: true },
		/** Everyone in «Personal», for the Jefatura picker. */
		people: { type: Array, required: true },
		/** Whether the sidebar offers HR's actions, as «Personal» does. */
		writes: { type: Boolean, default: false },
	},

	emits: ['close', 'saved'],
	setup: () => ({
		REGIMES,
		SHIFT_LABEL,
		regimes: Object.entries(REGIMES).map(([id, label]) => ({ id, label })),
		asDate,
		asDay,
		daysWord,
		longDay,
		serviceText,
		mdiCardAccountDetailsOutline,
		mdiHistory,
		number,
		rangeText,
		stamp,
	}),

	data() {
		return {
			state: this.entry.days ? 'loading' : 'ready',
			person: null,
			/** The open tab: «Resumen» or «Movimientos». */
			tab: 'summary',
			form: null,
			draft: {},
			error: '',
			saving: false,
			/** The Sick leave just recorded, as the API answered it; null until one is. */
			sickLeave: null,
			/** The Recount of the open form's change, as the API previews it; null until HR asks to see it. */
			recount: null,
		}
	},

	computed: {
		title() {
			return this.form ? `${TITLES[this.form]} · ${this.entry.name}` : this.entry.name
		},

		subname() {
			return cargoLine(this.entry.cargos)
		},

		cargo() {
			const cargo = cargoLine(this.entry.cargos) || '—'
			return this.person.shift ? `${cargo} · trabaja en turnos (el feriado legal se cuenta de lunes a viernes)` : cargo
		},

		/** The Balance of every open period, as the API sums it, newest period first. */
		totals() {
			return [...this.person.days.periods].sort((a, b) => b.period - a.period).map((balance) => ({
				key: `${balance.period}/${balance.leaveType}`,
				period: balance.period,
				name: balance.leaveTypeTitle.toLowerCase(),
				balance: balance.balance,
			}))
		},

		/** The Jefatura picker's placeholder: the Director's Requests are decided outside the app. */
		noJefatura() {
			return this.entry.director ? 'Decisión externa' : 'Sin jefatura directa (decide el Director/a)'
		},

		/** The Leave types with a Balance this year, for «Corregir saldo». */
		balanceTypes() {
			return this.person.days.balances.map((balance) => ({ id: balance.leaveType, label: balance.leaveTypeTitle }))
		},

		jefaturas() {
			return this.people.filter((person) => person.uid !== this.entry.uid).map(({ uid, name }) => ({ uid, name }))
		},
	},

	watch: {
		/** A changed field needs its Recount previewed again. */
		draft: {
			deep: true,
			handler() {
				this.recount = null
			},
		},
	},

	async mounted() {
		if (!this.entry.days) {
			return
		}
		try {
			this.person = (await ocsGet(`people/${encodeURIComponent(this.entry.uid)}`)).person
			this.state = 'ready'
		} catch {
			this.state = 'failed'
		}
	},

	methods: {
		open(form) {
			this.form = form
			this.tab = 'summary'
			this.error = ''
			this.draft = {
				complete: () => ({ startDate: '', priorMonths: '0', regime: 'estatutoAps', regimeFrom: '', shift: false, jefatura: null }),
				administrativeDays: () => ({ days: '' }),
				regime: () => ({ regime: this.person.regime === 'honorarios' ? 'estatutoAps' : 'honorarios', regimeFrom: '', reason: '' }),
				startDate: () => ({ startDate: this.person.startDate, reason: '' }),
				priorService: () => ({ priorMonths: String(this.person.priorMonths), reason: '' }),
				correction: () => ({ leaveType: 'annualLeave', period: String(this.person.days.year), days: '', reason: '' }),
				jefatura: () => ({ jefatura: this.person.jefatura?.uid ?? null }),
				standIn: () => ({ standIn: null, from: '', to: '' }),
				sickLeave: () => ({ from: '', to: '', givenNames: '', surnames: '' }),
				shift: () => ({ shift: this.person.shift }),
			}[form]()
		},

		close() {
			this.form = null
		},

		stepText(step) {
			if (step.kind === 'startDate') {
				return `Corrigió la fecha de ingreso: ${longDay(step.startDate)}`
			}
			if (step.kind === 'priorService') {
				return `Corrigió el servicio público anterior: ${serviceText(step.priorMonths)}`
			}
			if (step.kind === 'jefatura') {
				return `Asignó la jefatura: ${step.jefatura?.name ?? 'sin jefatura directa'}`
			}
			if (step.kind === 'shift') {
				return `Cambió el turno: ${step.shift ? 'trabaja en turnos' : 'no trabaja en turnos'}`
			}
			const regime = `${REGIMES[step.regime]} desde el ${longDay(step.from)}`
			return step.kind === 'completed' ? `Completó la ficha: ${regime}` : `Cambió el régimen: ${regime}`
		},

		async complete() {
			await this.save(() => ocsPost('people', {
				uid: this.entry.uid,
				startDate: this.draft.startDate,
				priorMonths: Number.parseInt(this.draft.priorMonths, 10) || 0,
				shift: this.draft.shift,
				jefatura: this.draft.jefatura,
				regime: this.draft.regime,
				regimeFrom: this.draft.regimeFrom || this.draft.startDate,
			}))
		},

		async setAdministrativeDays() {
			await this.save(() => ocsPost(`people/${encodeURIComponent(this.person.uid)}/administrative-days`, {
				days: Number(String(this.draft.days).replace(',', '.')),
			}))
		},

		async changeRegime() {
			const change = { regime: this.draft.regime, from: this.draft.regimeFrom }
			await this.previewThenSave(`people/${encodeURIComponent(this.person.uid)}/regimes`, change, { ...change, reason: this.draft.reason })
		},

		async correctStartDate() {
			const change = { startDate: this.draft.startDate }
			await this.previewThenSave(`people/${encodeURIComponent(this.person.uid)}/start-date`, change, { ...change, reason: this.draft.reason })
		},

		async correctPriorService() {
			const change = { priorMonths: Number(this.draft.priorMonths) }
			await this.previewThenSave(`people/${encodeURIComponent(this.person.uid)}/prior-service`, change, { ...change, reason: this.draft.reason })
		},

		async correctBalance() {
			await this.save(() => ocsPost(`people/${encodeURIComponent(this.person.uid)}/corrections`, {
				leaveType: this.draft.leaveType,
				period: Number.parseInt(this.draft.period, 10) || 0,
				days: Number(String(this.draft.days).replace(',', '.')),
				reason: this.draft.reason,
			}))
		},

		/**
		 * The first send shows the Recount of the change; the next one, with nothing changed, confirms it.
		 *
		 * @param path
		 * @param change
		 * @param body
		 */
		async previewThenSave(path, change, body) {
			if (this.recount) {
				await this.save(() => ocsPost(path, body))
				return
			}
			this.saving = true
			this.error = ''
			try {
				this.recount = (await ocsGet(`${path}/recount`, change)).recount
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudo calcular el recálculo. Inténtalo de nuevo.'
			} finally {
				this.saving = false
			}
		},

		async assignJefatura() {
			await this.save(() => ocsPost(`people/${encodeURIComponent(this.person.uid)}/jefatura`, { jefatura: this.draft.jefatura ?? '' }))
		},

		async changeShift() {
			await this.save(() => ocsPost(`people/${encodeURIComponent(this.person.uid)}/shift`, { shift: this.draft.shift }))
		},

		async nameStandIn() {
			await this.save(() => ocsPost(`people/${encodeURIComponent(this.person.uid)}/stand-ins`, { standIn: this.draft.standIn ?? '', from: this.draft.from, to: this.draft.to }))
		},

		async recordSickLeave() {
			this.saving = true
			this.error = ''
			try {
				this.sickLeave = (await ocsPost('sick-leaves', { uid: this.person.uid, ...this.draft })).request
				this.form = null
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudo registrar la licencia médica. Inténtalo de nuevo.'
			} finally {
				this.saving = false
			}
		},

		async save(call) {
			this.saving = true
			this.error = ''
			try {
				this.person = (await call()).person
				this.form = null
				this.$emit('saved')
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.'
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.rh-form {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
}

.rh-buttons {
	display: flex;
	flex-wrap: wrap;
	justify-content: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block: calc(var(--default-grid-baseline) * 3);
}

.rh-totals {
	margin: 0 0 calc(var(--default-grid-baseline) * 3);
	padding: 0;
	list-style: none;
}
</style>
