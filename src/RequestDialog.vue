<template>
	<NcDialog name="Nueva solicitud" size="large" @closing="$emit('close')">
		<NcSelect v-model="leaveType"
			class="rh-type"
			input-label="Tipo de permiso"
			:options="types"
			:reduce="(option) => option.id"
			:clearable="false" />
		<div v-if="leaveType === ACCUMULATION" class="rh-stack">
			<div class="rh-count" aria-live="polite">
				<p v-if="error" class="rh-error">
					{{ error }}
				</p>
				<template v-else-if="accumulation">
					<p>
						<span class="rh-count__days rh-number">{{ number(accumulation.days) }}</span>
						<strong>{{ daysWord(accumulation.days, 'habiles') }} de feriado legal {{ accumulation.year }} sin usar</strong>
					</p>
					<p>
						Si se aprueba y Recursos Humanos la registra, lo que te quede sin usar al cierre del año pasa a {{ accumulation.year + 1 }} y se junta con el feriado de ese año. Sin acumulación, caduca el 31 de diciembre.
					</p>
				</template>
			</div>
			<NcNoteCard v-for="warning in accumulation?.warnings ?? []" :key="warning" type="warning">
				{{ warning }}
			</NcNoteCard>
			<p v-for="reason in accumulation?.errors ?? []" :key="reason" class="rh-error">
				{{ reason }}
			</p>
			<p v-if="sendError" class="rh-error">
				{{ sendError }}
			</p>
			<NcTextArea v-model="comment" label="Comentario (opcional)" placeholder="Lo ve quien decide tu solicitud." />
			<p v-if="decider" class="rh-hint">
				{{ deciderText(decider) }}
			</p>
		</div>
		<div v-else class="rh-picker">
			<RangeCalendar :from="from"
				:to="to"
				:counted="count?.counted ?? null"
				:unit="count?.unit ?? 'habiles'"
				@pick="pick" />
			<div class="rh-stack">
				<div v-if="halves" class="rh-halves" role="radiogroup" aria-label="Día completo o medio día">
					<NcCheckboxRadioSwitch v-for="option in HALF_OPTIONS"
						:key="option.id"
						v-model="half"
						type="radio"
						name="rh-half"
						:value="option.id">
						{{ option.label }}
					</NcCheckboxRadioSwitch>
				</div>
				<div class="rh-dates">
					<NcDateTimePickerNative id="rh-from"
						:label="half ? 'Día' : 'Desde'"
						type="date"
						:model-value="asDate(from)"
						@update:model-value="from = asDay($event)" />
					<NcDateTimePickerNative v-if="!half"
						id="rh-to"
						label="Hasta"
						type="date"
						:model-value="asDate(to)"
						:min="asDate(from)"
						@update:model-value="to = asDay($event)" />
				</div>
				<div class="rh-count" aria-live="polite">
					<p v-if="from === ''">
						Elige la fecha de inicio en el calendario o en «Desde».
					</p>
					<p v-else-if="to === ''">
						Ahora elige la fecha de término.
					</p>
					<p v-else-if="error" class="rh-error">
						{{ error }}
					</p>
					<template v-else-if="count">
						<p>
							<span class="rh-count__days rh-number">{{ number(count.days) }}</span>
							<strong>{{ daysWord(count.days, count.unit) }}</strong>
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
						<p v-for="line in afterwards(count)" :key="`note-${line.year}`" class="rh-hint">
							<template v-if="line.accumulated > 0">
								El saldo {{ line.year }} incluye {{ number(line.accumulated) }} {{ daysWord(line.accumulated, count.unit) }} acumulados de {{ line.year - 1 }}, que se usan primero.
							</template>
							<template v-else-if="line.year > thisYear">
								El saldo {{ line.year }} es lo que te concederá el cierre de año el 1 de enero.
							</template>
						</p>
					</template>
				</div>
				<NcNoteCard v-for="warning in count?.warnings ?? []" :key="warning" type="warning">
					{{ warning }}
				</NcNoteCard>
				<p v-for="reason in count?.errors ?? []" :key="reason" class="rh-error">
					{{ reason }}
				</p>
				<p v-if="sendError" class="rh-error">
					{{ sendError }}
				</p>
				<NcTextArea v-model="comment" label="Comentario (opcional)" placeholder="Lo ve quien decide tu solicitud." />
				<p v-if="decider" class="rh-hint">
					{{ deciderText(decider) }}
				</p>
				<p class="rh-hint">
					Disponible: el saldo menos tus solicitudes en curso (pendientes o aprobadas sin registrar).
				</p>
			</div>
		</div>
		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				Volver
			</NcButton>
			<NcButton variant="primary" :disabled="!sendable" @click="send">
				Enviar solicitud
			</NcButton>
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
import { ocsGet, ocsPost, refusal } from './api.js'
import { asDate, asDay, daysWord, number, runs, shortDay } from './days.js'
import { LEAVE_TYPES } from './ledger.js'
import RangeCalendar from './RangeCalendar.vue'
import { ASKED, afterwards, deciderText } from './requests.js'

/** «Pedir acumulación del feriado legal», the dialog's mode that is not a Leave type. */
const ACCUMULATION = 'accumulation'

/** Whole days or a half day, for a Leave type taken by halves. */
const HALF_OPTIONS = [
	{ id: '', label: 'Día completo' },
	{ id: 'morning', label: 'Medio día: mañana' },
	{ id: 'afternoon', label: 'Medio día: tarde' },
]

/**
 * «Nueva solicitud» (recursos-humanos#4, #6, #9): the Leave type, whole or a half day, the range
 * calendar and the live count from the preview endpoint, which says which days count and which
 * do not, and why, the per-year Saldo / Disponible / Pides / Queda table, what the send warns of
 * and what would refuse it; then the send. «Pedir acumulación del feriado legal» is a mode with
 * its own preview.
 */
export default {
	name: 'RequestDialog',
	components: { NcButton, NcCheckboxRadioSwitch, NcDateTimePickerNative, NcDialog, NcNoteCard, NcSelect, NcTextArea, RangeCalendar },
	props: {
		/** Who decides the viewer's Requests, from their record; null while they have none. */
		decider: { type: Object, default: null },
	},
	emits: ['close', 'sent'],
	setup: () => ({ ACCUMULATION, HALF_OPTIONS, afterwards, asDate, asDay, daysWord, deciderText, number, runs }),
	data: () => ({
		leaveType: ASKED[0],
		types: [...ASKED.map((id) => ({ id, label: LEAVE_TYPES[id].name })), { id: ACCUMULATION, label: 'Pedir acumulación del feriado legal' }],
		from: '',
		to: '',
		/** '' for whole days, or the half of the one day asked. */
		half: '',
		/** The Accumulation preview, or null while it has none. */
		accumulation: null,
		thisYear: new Date().getFullYear(),
		comment: '',
		sendError: '',
		sending: false,
		/** The preview of the range, or null while it has none. */
		count: null,
		error: '',
		/** The latest preview asked for: an older answer that arrives late is dropped. */
		asked: 0,
	}),
	computed: {
		sendable() {
			const preview = this.leaveType === ACCUMULATION ? this.accumulation : this.count
			return preview !== null && preview.errors.length === 0 && !this.sending
		},
		/** Whether the Leave type is taken by halves: Administrative days (the halfDays Rule version). */
		halves() {
			return this.leaveType === 'administrativeDay'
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
			if (!this.halves) {
				this.half = ''
			}
			this.recount()
		},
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
	methods: {
		/** A day picked in the calendar starts a new range, or ends the one started; a half day is that one day. */
		pick(day) {
			if (this.half) {
				this.from = day
				this.to = day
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
			if (this.from === '' || this.to === '') {
				this.count = null
				return
			}
			try {
				const count = await ocsGet('requests/preview', { from: this.from, to: this.to, leaveType: this.leaveType, ...(this.half ? { half: this.half } : {}) })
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
		async send() {
			this.sending = true
			this.sendError = ''
			try {
				const { request } = this.leaveType === ACCUMULATION
					? await ocsPost('requests/accumulation', { comment: this.comment })
					: await ocsPost('requests', { leaveType: this.leaveType, from: this.from, to: this.to, comment: this.comment, ...(this.half ? { half: this.half } : {}) })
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
.rh-type {
	max-width: 300px;
	margin-block-end: calc(var(--default-grid-baseline) * 3);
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
