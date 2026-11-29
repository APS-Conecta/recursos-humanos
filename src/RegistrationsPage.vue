<template>
	<div class="rh-page">
		<h2>Por registrar</h2>
		<NcLoadingIcon v-if="state === 'loading'" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudo cargar «Por registrar». Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<template v-else>
			<NcNoteCard v-if="done" type="success">
				Registrada con folio {{ done.folio }}: {{ typeName(done).toLowerCase() }} de {{ done.person.name }}, {{ rangeText(done) }}. Ya cambió su saldo y le llegó un aviso.
			</NcNoteCard>
			<NcEmptyContent v-if="requests.length === 0"
				name="Nada por registrar"
				description="Cuando una jefatura o el Director/a apruebe una solicitud, aparece aquí.">
				<template #icon>
					<NcIconSvgWrapper :path="mdiClipboardCheckOutline" />
				</template>
			</NcEmptyContent>
			<template v-else>
				<p class="rh-hint">
					{{ requests.length === 1 ? '1 solicitud aprobada' : `${requests.length} solicitudes aprobadas` }}, la más antigua primero. El saldo cambia recién cuando la registras.
				</p>
				<article v-for="request in requests" :key="request.id" class="rh-card" :aria-label="`Solicitud de ${request.person.name}`">
					<div class="rh-card__head">
						<div>
							<strong>{{ request.person.name }}</strong>
							<div v-if="request.person.cargos.length > 0" class="rh-hint">
								{{ cargoLine(request.person.cargos) }}
							</div>
						</div>
						<div>
							<NcChip v-if="request.person.shift" text="Personal de turno" no-close />
							<NcChip :text="STATES[request.state].name" :variant="STATES[request.state].variant" no-close />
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
								{{ number(request.days) }} {{ daysWord(request.days, request.unit) }}
							</template>
							<template v-else>
								{{ number(request.adjustedDays) }} {{ daysWord(request.adjustedDays, request.unit) }}
								<span class="rh-hint">· la app contó {{ number(request.days) }}</span>
							</template>
						</dd>
						<dt>Saldo</dt>
						<dd class="rh-number">
							<div v-for="line in balanceAfter(request)" :key="line.year">
								{{ line.year }}: {{ number(line.before) }} → {{ number(line.after) }}
							</div>
						</dd>
						<template v-if="approval(request)">
							<dt>Aprobada</dt>
							<dd>{{ approval(request).actor.name }} {{ CAPACITIES[approval(request).capacity] ?? '' }} · {{ stamp(approval(request).at) }}</dd>
						</template>
					</dl>
					<form v-if="adjusting === request.id" class="rh-form" @submit.prevent="adjust(request)">
						<NcTextField v-model="days"
							type="number"
							min="0.5"
							step="0.5"
							label="Días del turno" />
						<NcTextArea v-model="reason"
							label="Motivo del ajuste (obligatorio)"
							placeholder="Por ejemplo: turno 4x4, en esas fechas tiene cuatro días de turno."
							:helper-text="`La app contó ${number(request.days)} de lunes a viernes. El motivo queda en el recorrido de la solicitud.`" />
					</form>
					<p v-if="errors[request.id]" class="rh-error">
						{{ errors[request.id] }}
					</p>
					<div class="rh-card__foot">
						<span class="rh-hint">Al registrarla recibe su folio, el saldo baja y {{ request.person.name }} recibe un aviso.</span>
						<template v-if="adjusting === request.id">
							<NcButton variant="tertiary" @click="adjusting = null">
								Volver
							</NcButton>
							<NcButton variant="primary" :disabled="busy" @click="adjust(request)">
								Guardar ajuste
							</NcButton>
						</template>
						<template v-else>
							<NcButton v-if="request.person.shift" variant="secondary" :disabled="busy" @click="startAdjusting(request)">
								Ajustar días
							</NcButton>
							<NcButton variant="primary" :disabled="busy" @click="register(request)">
								Registrar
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
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsGet, ocsPost, refusal } from './api.js'
import { daysWord, number } from './days.js'
import { mdiClipboardCheckOutline } from './icons.js'
import { cargoLine, stamp } from './people.js'
import { CAPACITIES, STATES, balanceAfter, rangeText, typeName } from './requests.js'

/**
 * «Por registrar» (recursos-humanos#7): the approved Requests, oldest first, each with the Balance
 * before and after it. Registering is one click; for shift staff, HR may first change the days
 * counted, with a reason.
 */
export default {
	name: 'RegistrationsPage',
	components: { NcButton, NcChip, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcTextArea, NcTextField },
	emits: ['registered'],
	setup: () => ({ CAPACITIES, STATES, balanceAfter, cargoLine, daysWord, mdiClipboardCheckOutline, number, rangeText, stamp, typeName }),
	data: () => ({
		state: 'loading',
		requests: [],
		/** The Request just registered, with its folio. */
		done: null,
		/** The Request whose days are being changed, and the new days and reason. */
		adjusting: null,
		days: '',
		reason: '',
		/** Each Request's last refusal, by id. */
		errors: {},
		busy: false,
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
		/** The step that approved the Request. */
		approval(request) {
			return request.trail.find((step) => step.kind === 'approved') ?? null
		},
		startAdjusting(request) {
			this.adjusting = request.id
			this.days = String(request.adjustedDays ?? request.days)
			this.reason = ''
		},
		async adjust(request) {
			await this.save(request, () => ocsPost(`requests/${request.id}/adjustment`, { days: Number(this.days), reason: this.reason }))
		},
		async register(request) {
			const answer = await this.save(request, () => ocsPost(`requests/${request.id}/registration`))
			if (answer) {
				this.done = answer.request
				this.$emit('registered')
			}
		},
		async save(request, call) {
			this.busy = true
			this.errors = { ...this.errors, [request.id]: '' }
			try {
				const answer = await call()
				this.adjusting = null
				await this.load()
				return answer
			} catch (error) {
				this.errors = { ...this.errors, [request.id]: refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.' }
				return null
			} finally {
				this.busy = false
			}
		},
	},
}
</script>
