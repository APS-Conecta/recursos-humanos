<template>
	<NcDialog name="Nueva solicitud" size="large" @closing="$emit('close')">
		<p v-if="loadError" class="rh-error">
			{{ loadError }}
		</p>
		<div class="rh-choices">
			<NcSelect v-if="people.length > 0"
				v-model="rut"
				class="rh-type"
				input-label="En nombre de"
				placeholder="Tú"
				:options="people.map((person) => ({ id: person.rut, label: person.name }))"
				:reduce="(option) => option.id" />
			<NcSelect v-model="leaveType"
				class="rh-type"
				input-label="Tipo de permiso"
				:options="offered.map((type) => ({ id: type.id, label: type.title }))"
				:reduce="(option) => option.id"
				:clearable="false" />
			<NcSelect v-if="chosen && chosen.relationships.length > 0"
				v-model="relationship"
				class="rh-type"
				input-label="Parentesco con la persona fallecida"
				:options="chosen.relationships.map((kin) => ({ id: kin.id, label: `${kin.title} · ${number(kin.days)} ${daysWord(kin.days, kin.unit)}` }))"
				:reduce="(option) => option.id"
				:clearable="false" />
		</div>
		<div class="rh-picker">
			<RangeCalendar :from="from"
				:to="lastDay"
				:counted="count?.counted ?? null"
				:unit="count?.unit ?? terms?.unit ?? 'habiles'"
				@pick="pick" />
			<div class="rh-stack">
				<div class="rh-dates">
					<NcDateTimePickerNative id="rh-from"
						label="Desde"
						type="date"
						:model-value="asDate(from)"
						@update:model-value="from = asDay($event)" />
					<NcDateTimePickerNative id="rh-to"
						label="Hasta"
						type="date"
						:model-value="asDate(lastDay)"
						:min="asDate(from)"
						:disabled="fixed || inHours"
						@update:model-value="to = asDay($event)" />
				</div>
				<NcTextField v-if="inHours"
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
						<table v-if="count.years.length > 1" class="rh-years" aria-label="Días por año">
							<thead>
								<tr>
									<th>Año</th>
									<th class="rh-years__days">
										Días
									</th>
								</tr>
							</thead>
							<tbody>
								<tr v-for="line in count.years" :key="line.year">
									<td>{{ line.year }}</td>
									<td class="rh-years__days rh-number">
										{{ number(line.days) }}
									</td>
								</tr>
							</tbody>
						</table>
						<p v-for="line in afterwards(count)" :key="line.year" class="rh-number">
							<strong>Disponible {{ line.year }}:</strong> {{ number(line.before) }} → <span :class="{ 'rh-error': line.after < 0 }">{{ number(line.after) }}</span>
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
				<NcTextArea v-model="comment" label="Comentario (opcional)" placeholder="Lo ve quien decide tu solicitud." />
				<p v-if="leaveType === NOTICE" class="rh-hint">
					Tu jefatura toma conocimiento del aviso: nadie lo decide y no descuenta de ningún saldo.
				</p>
				<p v-else-if="chosen && !chosen.needsApproval" class="rh-hint">
					Este permiso no requiere aprobación: va directo a Recursos Humanos para registrarlo.
				</p>
				<p v-else-if="decider && rut === null" class="rh-hint">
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
			<NcButton variant="primary" :disabled="!sendable" @click="send">
				{{ leaveType === NOTICE ? 'Enviar aviso' : 'Enviar solicitud' }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsGet, ocsPost, refusal } from './api.js'
import { asDate, asDay, daysWord, number, quantityWord, runs, shortDay } from './days.js'
import RangeCalendar from './RangeCalendar.vue'
import { afterwards, deciderText } from './requests.js'

/** The Absence notice's Leave type. */
const NOTICE = 'absenceNotice'

/**
 * «Nueva solicitud» (recursos-humanos#4, #6, #10, #11): «En nombre de» for HR and Jefaturas, the
 * Leave type with the relationship for a bereavement, the range calendar and the live count from
 * the preview endpoint, which says which days count and which do not, and why, what stays
 * Available, what would refuse the send and what it warns of; then the send. A fixed-length type
 * takes only its first day, and the preview gives its last; an hour-based type takes one day and
 * its hours. A person on honorarios is offered only the Absence notice (#12), and nobody else is
 * offered it for themselves.
 */
export default {
	name: 'RequestDialog',
	components: { NcButton, NcDateTimePickerNative, NcDialog, NcNoteCard, NcSelect, NcTextArea, NcTextField, RangeCalendar },
	props: {
		/** Who decides the viewer's Requests, from their record; null while they have none. */
		decider: { type: Object, default: null },
		/** Whether the viewer is on honorarios, so they inform an Absence notice and ask for nothing else. */
		honorarios: { type: Boolean, default: false },
	},
	emits: ['close', 'sent'],
	setup: () => ({ NOTICE, afterwards, asDate, asDay, daysWord, deciderText, number, quantityWord, runs }),
	data() {
		return {
			leaveType: this.honorarios ? NOTICE : 'annualLeave',
			/** The Leave types, as the API lists them with their unit, measure and days. */
			types: [],
			/** A bereavement's relationship; '' until one is picked. */
			relationship: '',
			/** The people the viewer may enter a Request for; none hides «En nombre de». */
			people: [],
			/** The RUT of the person the Request is entered for; null is the viewer. */
			rut: null,
			from: '',
			to: '',
			/** An hour-based type's hours, as typed; '' until typed. */
			hours: '',
			comment: '',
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
			return this.rut === null ? this.types.filter((type) => (type.id === NOTICE) === this.honorarios) : this.types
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
			return this.terms?.days != null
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
			return this.count !== null && this.count.errors.length === 0 && !this.sending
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
			this.recount()
		},
		relationship: 'recount',
		hours: 'recount',
		rut: 'recount',
		from: 'recount',
		to: 'recount',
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
		/** A day picked in the calendar starts a new range, or ends the one started; a fixed-length or hour-based type takes only its first day. */
		pick(day) {
			if (this.fixed || this.inHours) {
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
		/** What the preview and the send read: a fixed-length or hour-based type's last day is the app's, and the relationship, the hours and the RUT go only when they apply. */
		query() {
			return {
				leaveType: this.leaveType,
				from: this.from,
				to: this.fixed || this.inHours ? undefined : this.to,
				hours: this.inHours ? Number(this.hours) : undefined,
				relationship: this.relationship === '' ? undefined : this.relationship,
				rut: this.rut ?? undefined,
			}
		},
		async send() {
			this.sending = true
			this.sendError = ''
			try {
				const { request } = await ocsPost('requests', { ...this.query(), comment: this.comment })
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
	font-size: 28px;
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
