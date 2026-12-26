<template>
	<NcDialog name="Nueva solicitud" size="large" @closing="$emit('close')">
		<p v-if="loadError" class="rh-error">
			{{ loadError }}
		</p>
		<div class="rh-choices">
			<NcSelect
				v-if="people.length > 0 && leaveType !== ACCUMULATION"
				v-model="uid"
				class="rh-type"
				inputLabel="En nombre de"
				placeholder="Tú"
				:options="people.map((person) => ({ id: person.uid, label: person.name }))"
				:reduce="(option) => option.id" />
			<NcSelect
				v-model="leaveType"
				class="rh-type"
				inputLabel="Tipo de permiso"
				:options="options"
				:reduce="(option) => option.id"
				:clearable="false" />
			<NcSelect
				v-if="chosen && chosen.relationships.length > 0"
				v-model="relationship"
				class="rh-type"
				inputLabel="Parentesco con la persona fallecida"
				:options="chosen.relationships.map((kin) => ({ id: kin.id, label: `${kin.title} · ${number(kin.days)} ${daysWord(kin.days, kin.unit)}` }))"
				:reduce="(option) => option.id"
				:clearable="false" />
		</div>
		<div v-if="leaveType === ACCUMULATION" class="rh-stack">
			<div class="rh-count" aria-live="polite">
				<p v-if="error" class="rh-error">
					{{ error }}
				</p>
				<template v-else-if="accumulation">
					<p>
						<span class="rh-count__days rh-number">{{ number(accumulation.days) }}</span>
						<strong>{{ daysWord(accumulation.days, accumulation.unit) }} de feriado legal {{ accumulation.year }} sin usar</strong>
					</p>
					<p>
						Si se aprueba y Recursos Humanos la registra, lo que te quede sin usar al cierre del año pasa a {{ accumulation.year + 1 }} y se junta con el feriado de ese año. Sin acumulación, caduca el 31 de diciembre.
					</p>
				</template>
			</div>
			<p v-for="reason in accumulation?.errors ?? []" :key="reason" class="rh-error">
				{{ reason }}
			</p>
			<NcNoteCard v-for="warning in accumulation?.warnings ?? []" :key="warning" type="warning">
				{{ warning }}
			</NcNoteCard>
			<p v-if="sendError" class="rh-error">
				{{ sendError }}
			</p>
			<WrittenSignature v-model:givenNames="givenNames" v-model:surnames="surnames" />
			<NcTextArea v-model="comment" label="Comentario (opcional)" placeholder="Lo ve quien decide tu solicitud." />
			<p v-if="decider" class="rh-hint">
				{{ deciderText(decider) }}
			</p>
		</div>
		<div v-else class="rh-picker">
			<RangeCalendar
				:from="from"
				:to="lastDay"
				:counted="count?.counted ?? null"
				:unit="count?.unit ?? terms?.unit ?? 'habiles'"
				@pick="pick" />
			<div class="rh-stack">
				<div
					v-if="halves"
					class="rh-halves"
					role="radiogroup"
					aria-label="Día completo o medio día">
					<NcCheckboxRadioSwitch
						v-for="option in HALF_OPTIONS"
						:key="option.id"
						v-model="half"
						type="radio"
						name="rh-half"
						:value="option.id">
						{{ option.label }}
					</NcCheckboxRadioSwitch>
				</div>
				<div class="rh-dates">
					<NcDateTimePickerNative
						id="rh-from"
						:label="half ? 'Día' : 'Desde'"
						type="date"
						:modelValue="asDate(from)"
						@update:modelValue="from = asDay($event)" />
					<NcDateTimePickerNative
						v-if="!half"
						id="rh-to"
						label="Hasta"
						type="date"
						:modelValue="asDate(lastDay)"
						:min="asDate(from)"
						:disabled="fixed || inHours"
						@update:modelValue="to = asDay($event)" />
				</div>
				<NcTextField
					v-if="inHours"
					v-model="hours"
					label="Horas"
					type="number"
					min="0.5"
					max="24"
					step="0.5" />
				<div class="rh-count" aria-live="polite">
					<p v-if="chosen && chosen.relationships.length > 0 && relationship === ''">
						Elige el parentesco: de él dependen los días.
					</p>
					<p v-else-if="from === ''">
						Elige la fecha de inicio en el calendario o en «Desde».
					</p>
					<p v-else-if="inHours && hours === ''">
						Ahora escribe las horas: de 0,5 a 24, en horas enteras o medias horas.
					</p>
					<p v-else-if="!fixed && !inHours && to === ''">
						Ahora elige la fecha de término.
					</p>
					<p v-else-if="error" class="rh-error">
						{{ error }}
					</p>
					<template v-else-if="count">
						<p>
							<span class="rh-count__days rh-number">{{ number(count.days) }}</span>
							<strong>{{ quantityWord(count.days, count.unit, chosen?.measure) }}</strong>
						</p>
						<p><strong>Se cuentan:</strong> {{ runs(count.counted) || 'ninguno' }}</p>
						<p v-if="skipped">
							<strong>No se cuentan:</strong> {{ skipped }}
						</p>
						<table v-if="count.available.length > 0" class="rh-years" aria-label="Días por año">
							<thead>
								<tr>
									<th>Año</th>
									<th class="rh-years__days">
										Saldo
									</th>
									<th class="rh-years__days">
										Disponible
									</th>
									<th class="rh-years__days">
										Pides
									</th>
									<th class="rh-years__days">
										Queda
									</th>
								</tr>
							</thead>
							<tbody>
								<tr v-for="line in afterwards(count)" :key="line.year">
									<td>{{ line.year }}</td>
									<td class="rh-years__days rh-number">
										{{ number(line.balance) }}
									</td>
									<td class="rh-years__days rh-number">
										{{ number(line.before) }}
									</td>
									<td class="rh-years__days rh-number">
										{{ number(line.asked) }}
									</td>
									<td class="rh-years__days rh-number" :class="{ 'rh-error': line.after < 0 }">
										{{ number(line.after) }}
									</td>
								</tr>
							</tbody>
						</table>
						<p v-for="line in afterwards(count).filter((later) => later.year > thisYear)" :key="`note-${line.year}`" class="rh-hint">
							El saldo {{ line.year }} es lo que te concederá el cierre de año el 1 de enero.
						</p>
					</template>
				</div>
				<p v-if="fixed && terms" class="rh-hint">
					Son {{ number(terms.days) }} {{ daysWord(terms.days, terms.unit) }} desde el primer día: la app calcula el último.
				</p>
				<p v-for="reason in count?.errors ?? []" :key="reason" class="rh-error">
					{{ reason }}
				</p>
				<NcNoteCard v-for="warning in count?.warnings ?? []" :key="warning" type="warning">
					{{ warning }}
				</NcNoteCard>
				<p v-if="sendError" class="rh-error">
					{{ sendError }}
				</p>
				<WrittenSignature v-model:givenNames="givenNames" v-model:surnames="surnames" />
				<NcTextArea v-model="comment" label="Comentario (opcional)" placeholder="Lo ve quien decide tu solicitud." />
				<p v-if="leaveType === NOTICE" class="rh-hint">
					Tu jefatura toma conocimiento del aviso: nadie lo decide y no descuenta de ningún saldo.
				</p>
				<p v-else-if="chosen && !chosen.needsApproval" class="rh-hint">
					Este permiso no requiere aprobación: va directo a Recursos Humanos para registrarlo.
				</p>
				<p v-else-if="decider && uid === null" class="rh-hint">
					{{ deciderText(decider) }}
				</p>
				<p v-if="chosen?.balance" class="rh-hint">
					Disponible: el saldo menos tus solicitudes en curso (pendientes o aprobadas sin registrar).
				</p>
			</div>
		</div>
		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				Volver
			</NcButton>
			<BusyButton
				variant="primary"
				:busy="sending"
				:disabled="!sendable"
				@click="send">
				{{ leaveType === NOTICE ? 'Enviar aviso' : 'Enviar solicitud' }}
			</BusyButton>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import BusyButton from './BusyButton.vue'
import RangeCalendar from './RangeCalendar.vue'
import WrittenSignature from './WrittenSignature.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { asDate, asDay, daysWord, number, quantityWord, runs, shortDay } from './days.js'
import { afterwards, deciderText } from './requests.js'

/** The Absence notice's Leave type. */
const NOTICE = 'absenceNotice'

/** «Pedir acumulación del feriado legal», the dialog's mode that is not a Leave type. */
const ACCUMULATION = 'accumulation'

/** Whole days or a half day, for a Leave type taken by halves. */
const HALF_OPTIONS = [
	{ id: '', label: 'Día completo' },
	{ id: 'morning', label: 'Medio día: mañana' },
	{ id: 'afternoon', label: 'Medio día: tarde' },
]

/**
 * «Nueva solicitud» (recursos-humanos#4, #6, #9, #10, #11): «En nombre de» for HR and
 * Jefaturas, the Leave type, whole or a half day, with the relationship for a bereavement, the
 * range calendar and the live count from the preview endpoint, which says which days count and
 * which do not, and why, the per-year Saldo / Disponible / Pides / Queda table, what would refuse
 * the send and what it warns of; then the send. A fixed-length type takes only its first day, and
 * the preview gives its last; an hour-based type takes one day and its hours. A person on
 * honorarios is offered only the Absence notice (#12), and nobody else is offered it for
 * themselves. «Pedir acumulación del feriado legal» is a mode with its own preview.
 */
export default {
	name: 'RequestDialog',
	components: { BusyButton, NcButton, NcCheckboxRadioSwitch, NcDateTimePickerNative, NcDialog, NcNoteCard, NcSelect, NcTextArea, NcTextField, RangeCalendar, WrittenSignature },
	props: {
		/** Who decides the viewer's Requests, from their record; null while they have none. */
		decider: { type: Object, default: null },
		/** Whether the viewer is on honorarios, so they inform an Absence notice and ask for nothing else. */
		honorarios: { type: Boolean, default: false },
		/** The viewer's Balances this year, from their record; each says whether its Leave type is taken by halves. */
		balances: { type: Array, default: () => [] },
	},

	emits: ['close', 'sent'],
	setup: () => ({ ACCUMULATION, HALF_OPTIONS, NOTICE, afterwards, asDate, asDay, daysWord, deciderText, number, quantityWord, runs }),
	data() {
		return {
			leaveType: this.honorarios ? NOTICE : 'annualLeave',
			/** The Leave types, as the API lists them with their unit, measure and days. */
			types: [],
			/** A bereavement's relationship; '' until one is picked. */
			relationship: '',
			/** The people the viewer may enter a Request for; none hides «En nombre de». */
			people: [],
			/** The account of the person the Request is entered for; null is the viewer. */
			uid: null,
			from: '',
			to: '',
			/** '' for whole days, or the half of the one day asked. */
			half: '',
			/** An hour-based type's hours, as typed; '' until typed. */
			hours: '',
			/** The Accumulation preview, or null while it has none. */
			accumulation: null,
			thisYear: new Date().getFullYear(),
			comment: '',
			givenNames: '',
			surnames: '',
			sendError: '',
			sending: false,
			/** The preview of the range, or null while it has none. */
			count: null,
			error: '',
			/** Why the Leave types or «En nombre de» could not be read. */
			loadError: '',
			/** The latest preview asked for: an older answer that arrives late is dropped. */
			asked: 0,
		}
	},

	computed: {
		/** The Leave types the picker offers: for someone else, all; for the viewer, the Absence notice alone on honorarios, and every other type otherwise. */
		offered() {
			return this.uid === null ? this.types.filter((type) => (type.id === NOTICE) === this.honorarios) : this.types
		},

		/** The picker's options: the offered Leave types and, for the viewer under the Estatuto APS, «Pedir acumulación del feriado legal». */
		options() {
			const types = this.offered.map((type) => ({ id: type.id, label: type.title }))
			return this.uid === null && !this.honorarios ? [...types, { id: ACCUMULATION, label: 'Pedir acumulación del feriado legal' }] : types
		},

		/** The chosen Leave type as the API lists it; null until the list arrives. */
		chosen() {
			return this.types.find((type) => type.id === this.leaveType) ?? null
		},

		/** The chosen type's unit and days: a bereavement's, those of its relationship. */
		terms() {
			if (this.chosen === null || this.chosen.relationships.length === 0) {
				return this.chosen
			}
			return this.chosen.relationships.find((kin) => kin.id === this.relationship) ?? null
		},

		/** Whether the type's rule sets its days, so the app finds its last day. */
		fixed() {
			return (this.terms?.days ?? null) !== null
		},

		/** Whether the type counts hours, on one day. */
		inHours() {
			return this.chosen?.measure === 'hours'
		},

		/** The range's last day as the form shows it: a fixed-length type's from the preview, an hour-based type's its first. */
		lastDay() {
			if (this.fixed) {
				return this.count?.to ?? ''
			}
			return this.inHours ? this.from : this.to
		},

		sendable() {
			const preview = this.leaveType === ACCUMULATION ? this.accumulation : this.count
			return preview !== null && preview.errors.length === 0 && !this.sending
		},

		/** Whether the Leave type is taken by halves, as its Balance says. */
		halves() {
			return this.balances.find((balance) => balance.leaveType === this.leaveType)?.halves === true
		},

		/** The skipped days as the count box writes them: each holiday by name, then the weekends. */
		skipped() {
			const holidays = this.count.skipped.filter((day) => day.name !== null)
				.map((day) => `${shortDay(day.date)}, ${day.name} (día feriado${day.reason === 'weekend' ? ', fin de semana' : ''})`)
			const weekends = this.count.skipped.filter((day) => day.name === null).map((day) => day.date)
			return [...holidays, ...(weekends.length > 0 ? [`fin de semana: ${runs(weekends)}`] : [])].join(' · ')
		},
	},

	watch: {
		leaveType() {
			this.relationship = ''
			if (!this.halves) {
				this.half = ''
			}
			this.recount()
		},

		relationship: 'recount',
		hours: 'recount',
		uid: 'recount',
		from() {
			if (this.half) {
				this.to = this.from
			}
			this.recount()
		},

		to: 'recount',
		half() {
			if (this.half) {
				this.to = this.from
			}
			this.recount()
		},
	},

	async created() {
		try {
			const [{ leaveTypes }, { people }] = await Promise.all([ocsGet('leave-types'), ocsGet('requests/on-behalf')])
			this.types = leaveTypes
			this.people = people
		} catch (error) {
			this.loadError = refusal(error) ?? 'No se pudieron leer los tipos de permiso. Recarga la página.'
		}
	},

	methods: {
		/**
		 * A day picked in the calendar starts a new range, or ends the one started; a half day is that one day, and a fixed-length or hour-based type takes only its first day.
		 *
		 * @param day
		 */
		pick(day) {
			if (this.half) {
				this.from = day
				this.to = day
			} else if (this.fixed || this.inHours) {
				this.from = day
				this.to = ''
			} else if (this.from === '' || this.to !== '' || day < this.from) {
				this.from = day
				this.to = ''
			} else {
				this.to = day
			}
		},

		async recount() {
			const asked = ++this.asked
			this.error = ''
			this.sendError = ''
			if (this.leaveType === ACCUMULATION) {
				await this.previewAccumulation(asked)
				return
			}
			if (this.from === '' || (!this.fixed && !this.inHours && this.to === '') || (this.inHours && this.hours === '')
				|| (this.chosen?.relationships.length > 0 && this.relationship === '')) {
				this.count = null
				return
			}
			try {
				const count = await ocsGet('requests/preview', this.query())
				if (asked === this.asked) {
					this.count = count
				}
			} catch (error) {
				if (asked === this.asked) {
					this.count = null
					this.error = refusal(error) ?? 'No se pudieron contar los días. Recarga la página.'
				}
			}
		},

		async previewAccumulation(asked) {
			try {
				const accumulation = await ocsGet('requests/accumulation/preview')
				if (asked === this.asked) {
					this.accumulation = accumulation
				}
			} catch (error) {
				if (asked === this.asked) {
					this.accumulation = null
					this.error = refusal(error) ?? 'No se pudo revisar tu feriado legal. Recarga la página.'
				}
			}
		},

		/** What the preview and the send read: a fixed-length or hour-based type's last day is the app's, and the relationship, the hours, the half day and the account go only when they apply. */
		query() {
			return {
				leaveType: this.leaveType,
				from: this.from,
				to: this.fixed || this.inHours ? undefined : this.to,
				hours: this.inHours ? Number(this.hours) : undefined,
				relationship: this.relationship === '' ? undefined : this.relationship,
				half: this.half === '' ? undefined : this.half,
				uid: this.uid ?? undefined,
			}
		},

		/** What both sends add to the Request: the written signature and the comment. */
		written() {
			return { givenNames: this.givenNames, surnames: this.surnames, comment: this.comment }
		},

		async send() {
			this.sending = true
			this.sendError = ''
			try {
				const { request } = this.leaveType === ACCUMULATION
					? await ocsPost('requests/accumulation', this.written())
					: await ocsPost('requests', { ...this.query(), ...this.written() })
				this.$emit('sent', request)
			} catch (error) {
				this.sendError = refusal(error) ?? 'No se pudo enviar la solicitud. Inténtalo de nuevo.'
			} finally {
				this.sending = false
			}
		},
	},
}
</script>

<style scoped>
.rh-choices {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 3);
	margin-block-end: calc(var(--default-grid-baseline) * 3);
}

.rh-type {
	width: 300px;
	max-width: 100%;
}

.rh-picker {
	display: grid;
	grid-template-columns: minmax(0, 300px) minmax(0, 1fr);
	gap: calc(var(--default-grid-baseline) * 4);
	align-items: start;
	padding-block-end: calc(var(--default-grid-baseline) * 2);
}

.rh-stack {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
}

.rh-halves {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}

.rh-dates {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: calc(var(--default-grid-baseline) * 3);
}

.rh-count {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 1.5);
	padding: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 3.5);
	border-radius: var(--border-radius-large);
	background: var(--color-primary-element-light);
}

.rh-count p {
	margin: 0;
}

.rh-count__days {
	margin-inline-end: var(--default-grid-baseline);
	color: var(--color-primary-element-light-text);
	font-size: 1.875rem;
	font-weight: bold;
}

.rh-years {
	border-collapse: collapse;
}

.rh-years th,
.rh-years td {
	padding: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 3) var(--default-grid-baseline) 0;
	text-align: start;
}

.rh-years .rh-years__days {
	text-align: end;
}

@media (max-width: 700px) {
	.rh-picker {
		grid-template-columns: minmax(0, 1fr);
	}
}
</style>
