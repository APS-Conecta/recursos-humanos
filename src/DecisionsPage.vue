<template>
	<div class="rh-page">
		<h2>Por decidir</h2>
		<Spinner v-if="state === 'loading'" label="Cargando las solicitudes por decidir…" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudo cargar «Por decidir». Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<template v-else>
			<p v-if="subtitle" class="rh-hint">
				{{ subtitle }}
			</p>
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
						<div class="rh-card__chips">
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
					<AlsoAbsent :absences="request.overlap" />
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
							<BusyButton
								variant="primary"
								:busy="busy === `${request.id}/cancellation/non-confirmation`"
								:disabled="busy !== ''"
								@click="notConfirm(request)">
								No confirmar anulación
							</BusyButton>
						</template>
						<template v-else>
							<NcButton variant="secondary" :disabled="busy !== ''" @click="startRejecting(request)">
								No confirmar
							</NcButton>
							<BusyButton
								variant="primary"
								:busy="busy === `${request.id}/cancellation/confirmation`"
								:disabled="busy !== ''"
								@click="confirm(request)">
								Confirmar anulación
							</BusyButton>
						</template>
					</div>
					<div v-else-if="request.state === 'informed'" class="rh-card__foot">
						<span class="rh-hint">Te informa una ausencia: está a honorarios, así que nadie la decide y no descuenta de ningún saldo.</span>
						<BusyButton
							variant="primary"
							:busy="busy === `${request.id}/acknowledgement`"
							:disabled="busy !== ''"
							@click="acknowledge(request)">
							Tomar conocimiento
						</BusyButton>
					</div>
					<div v-else class="rh-card__foot">
						<span class="rh-hint">Decides {{ capacityText(request.decider?.capacity, request.decider?.standsInFor) ?? '' }}. Si la apruebas, pasa a Recursos Humanos: el saldo cambia recién cuando la registra.</span>
						<template v-if="rejecting === request.id">
							<NcButton variant="tertiary" @click="rejecting = null">
								Volver
							</NcButton>
							<BusyButton
								variant="primary"
								:busy="busy === `${request.id}/rejection`"
								:disabled="busy !== ''"
								@click="reject(request)">
								Rechazar solicitud
							</BusyButton>
						</template>
						<template v-else>
							<NcButton variant="secondary" :disabled="busy !== ''" @click="startRejecting(request)">
								Rechazar
							</NcButton>
							<BusyButton
								variant="primary"
								:busy="busy === `${request.id}/approval`"
								:disabled="busy !== ''"
								@click="approve(request)">
								Aprobar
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
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import AlsoAbsent from './AlsoAbsent.vue'
import BusyButton from './BusyButton.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { Spinner } from './aps/spinner.js'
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
 * card lists «También ausentes esos días» (recursos-humanos#122) and says «Pide más de lo
 * disponible en <año>.» for a year whose Available it exceeds, which approving refuses
 * (recursos-humanos#18).
 */
export default {
	name: 'DecisionsPage',
	components: { AlsoAbsent, BusyButton, NcButton, NcChip, NcEmptyContent, NcIconSvgWrapper, NcNoteCard, NcTextArea, Spinner },
	emits: ['decided'],
	setup: () => ({ CANCELLATIONS, LATE, STATES, afterwards, capacityText, cargoLine, mdiAccountCheckOutline, number, quantityWord, rangeText, runs, stamp, typeName }),
	data: () => ({
		state: 'loading',
		requests: [],
		delegation: null,
		/** The Request whose rejection or Cancellation not confirmed is being written, and its reason. */
		rejecting: null,
		reason: '',
		/** Each Request's last refusal, by id. */
		errors: {},
		/** The Request and the decision being saved, `<id>/<path>`, so that its button alone is busy, or ''. */
		busy: '',
	}),

	computed: {
		/** Whether the viewer decides some Request by the Director's Delegation. */
		delegates() {
			return this.requests.some((request) => ['delegation', 'standIn'].includes(request.decider?.capacity))
		},

		subtitle() {
			if (this.delegates) {
				return `Decides por delegación del Director/a · ${delegationText(this.delegation)}`
			}
			if (this.requests.length === 0) {
				return ''
			}
			return this.delegation ? 'Solicitudes de las personas sin jefatura directa, de las que eres jefatura o de las jefaturas ausentes.' : 'Solicitudes de todas las personas: Recursos Humanos todavía no registra la delegación del Director/a.'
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
				this.state = 'ready'
			} catch {
				this.state = 'failed'
			}
		},

		startRejecting(request) {
			this.rejecting = request.id
			this.reason = ''
		},

		async approve(request) {
			await this.decide(request, 'approval')
		},

		async reject(request) {
			await this.decide(request, 'rejection', { reason: this.reason })
		},

		async acknowledge(request) {
			await this.decide(request, 'acknowledgement')
		},

		async confirm(request) {
			await this.decide(request, 'cancellation/confirmation')
		},

		async notConfirm(request) {
			await this.decide(request, 'cancellation/non-confirmation', { reason: this.reason })
		},

		async decide(request, path, body) {
			this.busy = `${request.id}/${path}`
			this.errors = { ...this.errors, [request.id]: '' }
			try {
				await ocsPost(`requests/${request.id}/${path}`, body)
				this.rejecting = null
				this.$emit('decided')
				await this.load()
			} catch (error) {
				this.errors = { ...this.errors, [request.id]: refusal(error) ?? 'No se pudo guardar la decisión. Inténtalo de nuevo.' }
			} finally {
				this.busy = ''
			}
		},
	},
}
</script>
