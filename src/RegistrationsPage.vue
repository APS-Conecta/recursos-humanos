<template>
	<div class="rh-page">
		<h2>Por registrar</h2>
		<Spinner v-if="state === 'loading'" label="Cargando las solicitudes por registrar…" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudo cargar «Por registrar». Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<template v-else>
			<NcNoteCard v-if="done?.state === 'cancelled'" type="success">
				Anulación registrada: {{ typeName(done).toLowerCase() }} de {{ done.person.name }}, {{ rangeText(done) }}. Sus días vuelven a su disponible y le llegó un aviso.
			</NcNoteCard>
			<NcNoteCard v-else-if="done" type="success">
				Registrada con folio {{ done.folio }}: {{ typeName(done).toLowerCase() }} de {{ done.person.name }}, {{ rangeText(done) }}. Ya cambió su saldo y le llegó un aviso.
			</NcNoteCard>
			<NcEmptyContent
				v-if="requests.length === 0"
				name="Nada por registrar"
				description="Cuando una jefatura o el Director/a apruebe una solicitud o confirme una anulación, aparece aquí.">
				<template #icon>
					<NcIconSvgWrapper :path="mdiClipboardCheckOutline" />
				</template>
			</NcEmptyContent>
			<template v-else>
				<p class="rh-hint">
					{{ requests.length === 1 ? '1 solicitud por registrar' : `${requests.length} solicitudes por registrar` }}: aprobadas, del Director/a con decisión externa o con anulación confirmada, la más antigua primero. El saldo cambia recién cuando la registras.
				</p>
				<article
					v-for="request in requests"
					:key="request.id"
					class="rh-card"
					:aria-label="`Solicitud de ${request.person.name}`">
					<div class="rh-card__head">
						<div>
							<strong>{{ request.person.name }}</strong>
							<div v-if="request.person.cargos.length > 0" class="rh-hint">
								{{ cargoLine(request.person.cargos) }}
							</div>
						</div>
						<div>
							<NcChip v-if="request.person.shift" text="Personal de turno" noClose />
							<NcChip
								v-if="request.late"
								:text="LATE.name"
								:variant="LATE.variant"
								noClose />
							<NcChip
								v-if="request.cancellation === 'confirmed'"
								:text="CANCELLATIONS.confirmed.name"
								:variant="CANCELLATIONS.confirmed.variant"
								noClose />
							<NcChip
								v-else
								:text="STATES[request.state].name"
								:variant="STATES[request.state].variant"
								noClose />
						</div>
					</div>
					<dl class="rh-record">
						<dt>Tipo de permiso</dt>
						<dd><strong>{{ typeName(request) }}</strong></dd>
						<dt>Fechas</dt>
						<dd>{{ rangeText(request) }}</dd>
						<dt>Días</dt>
						<dd>
							<template v-if="request.adjustedDays === null">
								{{ number(request.days) }} {{ quantityWord(request.days, request.unit, request.measure) }}
							</template>
							<template v-else>
								{{ number(request.adjustedDays) }} {{ quantityWord(request.adjustedDays, request.unit, request.measure) }}
								<span class="rh-hint">· la app contó {{ number(request.days) }}</span>
							</template>
						</dd>
						<template v-if="request.cancellation === 'confirmed'">
							<dt>Folio</dt>
							<dd>{{ request.folio ?? 'sin folio: no se registró' }}</dd>
							<dt>Anulación confirmada</dt>
							<dd>{{ latestStep(request, 'cancellationConfirmed').actor.name }} {{ capacityText(latestStep(request, 'cancellationConfirmed').capacity, latestStep(request, 'cancellationConfirmed').standsInFor) ?? '' }} · {{ stamp(latestStep(request, 'cancellationConfirmed').at) }}</dd>
						</template>
						<template v-else>
							<dt>Saldo</dt>
							<dd class="rh-number">
								<div v-for="line in balanceAfter(request)" :key="line.year">
									{{ line.year }}: {{ number(line.before) }} → {{ number(line.after) }}
								</div>
							</dd>
						</template>
						<template v-if="latestStep(request, 'approved')">
							<dt>Aprobada</dt>
							<dd>{{ latestStep(request, 'approved').actor.name }} {{ capacityText(latestStep(request, 'approved').capacity, latestStep(request, 'approved').standsInFor) ?? '' }} · {{ stamp(latestStep(request, 'approved').at) }}</dd>
						</template>
					</dl>
					<form v-if="request.state === 'pending'" class="rh-form" @submit.prevent="register(request, 'outside-registration')">
						<NcTextField
							:modelValue="documents[request.id]?.number ?? ''"
							label="N° del documento externo"
							placeholder="Por ejemplo: decreto alcaldicio N° 456."
							@update:modelValue="documents[request.id] = { ...documents[request.id], number: $event }" />
						<NcDateTimePickerNative
							:id="`rh-document-${request.id}`"
							:modelValue="asDate(documents[request.id]?.date)"
							type="date"
							label="Fecha del documento"
							@update:modelValue="documents[request.id] = { ...documents[request.id], date: asDay($event) }" />
					</form>
					<form v-else-if="adjusting === request.id" class="rh-form" @submit.prevent="adjust(request)">
						<NcTextField
							v-model="days"
							type="number"
							min="0.5"
							step="0.5"
							label="Días del turno" />
						<NcTextArea
							v-model="reason"
							label="Motivo del ajuste (obligatorio)"
							placeholder="Por ejemplo: turno 4x4, en esas fechas tiene cuatro días de turno."
							:helperText="`La app contó ${number(request.days)} de lunes a viernes. El motivo queda en el recorrido de la solicitud.`" />
					</form>
					<p v-if="errors[request.id]" class="rh-error">
						{{ errors[request.id] }}
					</p>
					<div v-if="request.cancellation === 'confirmed'" class="rh-card__foot">
						<span class="rh-hint">Al registrar la anulación, la solicitud queda anulada{{ request.state === 'registered' ? ', un movimiento de anulación devuelve sus días al saldo' : '' }} y {{ request.person.name }} recibe un aviso.</span>
						<BusyButton
							variant="primary"
							:busy="busy === `${request.id}/cancellation/registration`"
							:disabled="busy !== ''"
							@click="register(request, 'cancellation/registration')">
							Registrar anulación
						</BusyButton>
					</div>
					<div v-else-if="request.state === 'pending'" class="rh-card__foot">
						<span class="rh-hint">Decisión externa: la solicitud del Director/a se decide fuera de la app. Regístrala con el número y la fecha del documento; recibe su folio y el saldo baja.</span>
						<BusyButton
							variant="primary"
							:busy="busy === `${request.id}/outside-registration`"
							:disabled="busy !== ''"
							@click="register(request, 'outside-registration')">
							Registrar
						</BusyButton>
					</div>
					<div v-else class="rh-card__foot">
						<span class="rh-hint">Al registrarla recibe su folio, el saldo baja y {{ request.person.name }} recibe un aviso.</span>
						<template v-if="adjusting === request.id">
							<NcButton variant="tertiary" @click="adjusting = null">
								Volver
							</NcButton>
							<BusyButton
								variant="primary"
								:busy="busy === `${request.id}/adjustment`"
								:disabled="busy !== ''"
								@click="adjust(request)">
								Guardar ajuste
							</BusyButton>
						</template>
						<template v-else>
							<NcButton
								v-if="request.person.shift"
								variant="secondary"
								:disabled="busy !== ''"
								@click="startAdjusting(request)">
								Ajustar días
							</NcButton>
							<BusyButton
								variant="primary"
								:busy="busy === `${request.id}/registration`"
								:disabled="busy !== ''"
								@click="register(request, 'registration')">
								Registrar
							</BusyButton>
						</template>
					</div>
				</article>
			</template>
		</template>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import BusyButton from './BusyButton.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { Spinner } from './aps/spinner.js'
import { asDate, asDay, number, quantityWord } from './days.js'
import { mdiClipboardCheckOutline } from './icons.js'
import { cargoLine, stamp } from './people.js'
import { balanceAfter, CANCELLATIONS, capacityText, LATE, latestStep, rangeText, STATES, typeName } from './requests.js'

/**
 * «Por registrar» (recursos-humanos#7): the approved Requests, oldest first, each with the Balance
 * before and after it. Registering is one click; for shift staff, HR may first change the days
 * counted, with a reason. The confirmed Cancellations wait here too, each registered in one
 * click (recursos-humanos#8), and so do the Director's pending Requests, decided outside the app,
 * which HR registers with the outside document's number and date (recursos-humanos#13).
 */
export default {
	name: 'RegistrationsPage',
	components: { BusyButton, NcButton, NcChip, NcDateTimePickerNative, NcEmptyContent, NcIconSvgWrapper, NcNoteCard, NcTextArea, NcTextField, Spinner },
	emits: ['registered'],
	setup: () => ({ CANCELLATIONS, LATE, STATES, asDate, asDay, balanceAfter, capacityText, latestStep, cargoLine, mdiClipboardCheckOutline, number, quantityWord, rangeText, stamp, typeName }),
	data: () => ({
		state: 'loading',
		requests: [],
		/** The Request just registered, with its folio, or just cancelled. */
		done: null,
		/** The Request whose days are being changed, and the new days and reason. */
		adjusting: null,
		days: '',
		reason: '',
		/** The outside document each Director's Request is registered with, its number and date, by id. */
		documents: {},
		/** Each Request's last refusal, by id. */
		errors: {},
		/** The Request and the step being saved, `<id>/<path>`, so that its button alone is busy, or ''. */
		busy: '',
	}),

	mounted() {
		this.load()
	},

	methods: {
		async load() {
			try {
				this.requests = (await ocsGet('registrations')).requests
				this.state = 'ready'
			} catch {
				this.state = 'failed'
			}
		},

		startAdjusting(request) {
			this.adjusting = request.id
			this.days = String(request.adjustedDays ?? request.days)
			this.reason = ''
		},

		async adjust(request) {
			await this.save(request, 'adjustment', { days: Number(this.days), reason: this.reason })
		},

		/**
		 * «Registrar», with the outside document for the Director's Request, or «Registrar anulación», by the route under the Request.
		 *
		 * @param request
		 * @param path
		 */
		async register(request, path) {
			const { number = '', date = '' } = this.documents[request.id] ?? {}
			const document = path === 'outside-registration' ? { documentNumber: number, documentDate: date } : undefined
			const answer = await this.save(request, path, document)
			if (answer) {
				delete this.documents[request.id]
				this.done = answer.request
				this.$emit('registered')
			}
		},

		async save(request, path, body) {
			this.busy = `${request.id}/${path}`
			this.errors = { ...this.errors, [request.id]: '' }
			try {
				const answer = await ocsPost(`requests/${request.id}/${path}`, body)
				this.adjusting = null
				await this.load()
				return answer
			} catch (error) {
				this.errors = { ...this.errors, [request.id]: refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.' }
				return null
			} finally {
				this.busy = ''
			}
		},
	},
}
</script>
