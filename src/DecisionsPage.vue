<template>
	<div class="rh-page">
		<h2>Por decidir</h2>
		<NcLoadingIcon v-if="state === 'loading'" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudo cargar «Por decidir». Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<template v-else>
			<p v-if="subtitle" class="rh-hint">
				{{ subtitle }}
			</p>
			<NcNoteCard v-if="delegates && !delegation" type="warning" heading="Falta la delegación">
				Recursos Humanos todavía no registra la delegación del Director/a. Sin ella no puedes aprobar ni rechazar: avísale.
			</NcNoteCard>
			<NcEmptyContent
				v-if="requests.length === 0"
				name="Nada por decidir"
				description="Cuando alguien de tu equipo pida días, aparece aquí y te llega un aviso.">
				<template #icon>
					<NcIconSvgWrapper :path="mdiAccountCheckOutline" />
				</template>
			</NcEmptyContent>
			<template v-else>
				<h3>Solicitudes</h3>
				<p class="rh-hint">
					{{ requests.length === 1 ? '1 solicitud' : `${requests.length} solicitudes` }}, la más antigua primero.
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
						<NcChip
							v-if="request.late"
							:text="LATE.name"
							:variant="LATE.variant"
							noClose />
						<NcChip
							v-if="request.cancellation === 'asked'"
							:text="CANCELLATIONS.asked.name"
							:variant="CANCELLATIONS.asked.variant"
							noClose />
						<NcChip
							v-else
							:text="STATES[request.state].name"
							:variant="STATES[request.state].variant"
							noClose />
					</div>
					<dl class="rh-record">
						<dt>Tipo de permiso</dt>
						<dd><strong>{{ typeName(request) }}</strong></dd>
						<dt>Fechas</dt>
						<dd>{{ rangeText(request) }}</dd>
						<dt>Días</dt>
						<dd>
							{{ number(request.days) }} {{ quantityWord(request.days, request.unit, request.measure) }}
							<div v-if="request.skipped.length > 0" class="rh-hint">
								No se cuentan: {{ runs(request.skipped.map((day) => day.date)) }}
							</div>
						</dd>
						<template v-if="request.cancellation !== 'asked' && request.available.length > 0">
							<dt>Disponible</dt>
							<dd class="rh-number">
								<div v-for="line in afterwards(request)" :key="line.year">
									{{ line.year }}: {{ number(line.before) }} → <span :class="{ 'rh-error': line.after < 0 }">{{ number(line.after) }}</span>
								</div>
								<span class="rh-hint">El saldo menos sus otras solicitudes en curso.</span>
							</dd>
						</template>
						<template v-if="request.comment">
							<dt>Comentario</dt>
							<dd>«{{ request.comment }}»</dd>
						</template>
						<dt>{{ request.state === 'informed' ? 'Informada' : 'Pedida' }}</dt>
						<dd>{{ stamp(request.trail[0].at) }}</dd>
					</dl>
					<NcNoteCard v-for="year in aboveAvailable(request)" :key="`above-${year}`" type="error">
						Pide más de lo disponible en {{ year }}.
					</NcNoteCard>
					<NcNoteCard v-for="warning in request.warnings" :key="warning" type="warning">
						{{ warning }}
					</NcNoteCard>
					<NcNoteCard v-if="awayDuring(request).length > 0" type="info" heading="Del equipo, ausentes en esas fechas">
						<div v-for="absence in awayDuring(request)" :key="absence.id">
							{{ absence.person.name }} · {{ absence.leaveTypeTitle }}, {{ rangeText(absence) }}
						</div>
					</NcNoteCard>
					<div v-if="rejecting === request.id && request.cancellation === 'asked'" class="rh-form">
						<NcTextArea
							v-model="reason"
							label="Motivo (obligatorio)"
							placeholder="Por ejemplo: esa semana ya está cubierta con tu reemplazo."
							:helperText="`${request.person.name} lo ve en su solicitud, que sigue como estaba.`" />
					</div>
					<div v-else-if="rejecting === request.id" class="rh-form">
						<NcTextArea
							v-model="reason"
							label="Motivo del rechazo (obligatorio)"
							placeholder="Por ejemplo: ese día el vacunatorio queda sin personal. ¿Puedes pedir otra fecha?"
							:helperText="`${request.person.name} lo ve en su solicitud. El rechazo siempre lleva motivo, también en el feriado legal (regla del establecimiento).`" />
					</div>
					<p v-if="errors[request.id]" class="rh-error">
						{{ errors[request.id] }}
					</p>
					<div v-if="request.cancellation === 'asked'" class="rh-card__foot">
						<span class="rh-hint">Pide anular una solicitud {{ STATES[request.state].name.toLowerCase() }}. Decides {{ capacityText(request.decider?.capacity, request.decider?.standsInFor) ?? '' }}. Si la confirmas, Recursos Humanos registra la anulación: recién ahí vuelven sus días.</span>
						<template v-if="rejecting === request.id">
							<NcButton variant="tertiary" @click="rejecting = null">
								Volver
							</NcButton>
							<NcButton variant="primary" :disabled="busy" @click="notConfirm(request)">
								No confirmar anulación
							</NcButton>
						</template>
						<template v-else>
							<NcButton variant="secondary" :disabled="busy" @click="startRejecting(request)">
								No confirmar
							</NcButton>
							<NcButton variant="primary" :disabled="busy" @click="confirm(request)">
								Confirmar anulación
							</NcButton>
						</template>
					</div>
					<div v-else-if="request.state === 'informed'" class="rh-card__foot">
						<span class="rh-hint">Te informa una ausencia: está a honorarios, así que nadie la decide y no descuenta de ningún saldo.</span>
						<NcButton variant="primary" :disabled="busy" @click="acknowledge(request)">
							Tomar conocimiento
						</NcButton>
					</div>
					<div v-else class="rh-card__foot">
						<span class="rh-hint">Decides {{ capacityText(request.decider?.capacity, request.decider?.standsInFor) ?? '' }}. Si la apruebas, pasa a Recursos Humanos: el saldo cambia recién cuando la registra.</span>
						<template v-if="rejecting === request.id">
							<NcButton variant="tertiary" @click="rejecting = null">
								Volver
							</NcButton>
							<NcButton variant="primary" :disabled="busy" @click="reject(request)">
								Rechazar solicitud
							</NcButton>
						</template>
						<template v-else>
							<NcButton variant="secondary" :disabled="busy" @click="startRejecting(request)">
								Rechazar
							</NcButton>
							<NcButton variant="primary" :disabled="busy" @click="approve(request)">
								Aprobar
							</NcButton>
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
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { ocsGet, ocsPost, refusal } from './api.js'
import { number, quantityWord, runs } from './days.js'
import { mdiAccountCheckOutline } from './icons.js'
import { cargoLine, stamp } from './people.js'
import { afterwards, CANCELLATIONS, capacityText, delegationText, LATE, rangeText, STATES, typeName } from './requests.js'

/**
 * «Por decidir» (recursos-humanos#6): the pending Requests the viewer decides, oldest first, each
 * with the person's Available before and after it. Approving is one click; rejecting needs a
 * written reason the person reads. The asked Cancellations wait here too (recursos-humanos#8):
 * confirming is one click; not confirming needs a written reason. So do the Absence notices of
 * people on honorarios (recursos-humanos#12), which the viewer acknowledges in one click. Each
 * card lists the teammates away on overlapping dates (recursos-humanos#14), a Sick leave as
 * «Ausente», and says «Pide más de lo disponible en <año>.» for a year whose Available it exceeds,
 * which approving refuses (recursos-humanos#18).
 */
export default {
	name: 'DecisionsPage',
	components: { NcButton, NcChip, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcTextArea },
	emits: ['decided'],
	setup: () => ({ CANCELLATIONS, LATE, STATES, afterwards, capacityText, cargoLine, mdiAccountCheckOutline, number, quantityWord, rangeText, runs, stamp, typeName }),
	data: () => ({
		state: 'loading',
		requests: [],
		delegation: null,
		/** The teammates away on each card's dates: {request, absence}, as the API answers them. */
		away: [],
		/** The Request whose rejection or Cancellation not confirmed is being written, and its reason. */
		rejecting: null,
		reason: '',
		/** Each Request's last refusal, by id. */
		errors: {},
		busy: false,
	}),

	computed: {
		/** Whether the viewer decides some Request by the Director's Delegation. */
		delegates() {
			return this.requests.some((request) => ['delegation', 'standIn'].includes(request.decider?.capacity))
		},

		subtitle() {
			if (this.delegates) {
				return this.delegation
					? `Decides por delegación del Director/a · ${delegationText(this.delegation)}`
					: 'Decides por delegación del Director/a.'
			}
			return this.requests.length > 0 ? 'Solicitudes de las personas sin jefatura directa, de las que eres jefatura o de las jefaturas ausentes.' : ''
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * The years in which a pending Request asks more than Available, as a correction of the Balance after the ask can leave it (#18).
		 *
		 * @param request
		 */
		aboveAvailable(request) {
			return request.cancellation === 'asked' ? [] : afterwards(request).filter((line) => line.after < 0).map((line) => line.year)
		},

		async load() {
			try {
				const queue = await ocsGet('decisions')
				this.requests = queue.requests
				this.delegation = queue.delegation
				this.away = queue.away
				this.state = 'ready'
			} catch {
				this.state = 'failed'
			}
		},

		/**
		 * The teammates away on the Request's dates, soonest first.
		 *
		 * @param request
		 */
		awayDuring(request) {
			return this.away.filter((line) => line.request === request.id).map((line) => line.absence)
		},

		startRejecting(request) {
			this.rejecting = request.id
			this.reason = ''
		},

		async approve(request) {
			await this.decide(request, () => ocsPost(`requests/${request.id}/approval`))
		},

		async reject(request) {
			await this.decide(request, () => ocsPost(`requests/${request.id}/rejection`, { reason: this.reason }))
		},

		async acknowledge(request) {
			await this.decide(request, () => ocsPost(`requests/${request.id}/acknowledgement`))
		},

		async confirm(request) {
			await this.decide(request, () => ocsPost(`requests/${request.id}/cancellation/confirmation`))
		},

		async notConfirm(request) {
			await this.decide(request, () => ocsPost(`requests/${request.id}/cancellation/non-confirmation`, { reason: this.reason }))
		},

		async decide(request, call) {
			this.busy = true
			this.errors = { ...this.errors, [request.id]: '' }
			try {
				await call()
				this.rejecting = null
				this.$emit('decided')
				await this.load()
			} catch (error) {
				this.errors = { ...this.errors, [request.id]: refusal(error) ?? 'No se pudo guardar la decisión. Inténtalo de nuevo.' }
			} finally {
				this.busy = false
			}
		},
	},
}
</script>
