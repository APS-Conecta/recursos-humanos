<template>
	<NcAppSidebar :name="typeName(request)" :subname="rangeText(request)" @close="$emit('close')">
		<div class="rh-sidebar">
			<p class="rh-chips">
				<NcChip :text="STATES[request.state].name" :variant="STATES[request.state].variant" noClose />
				<NcChip
					v-if="request.late"
					:text="LATE.name"
					:variant="LATE.variant"
					noClose />
				<NcChip
					v-if="request.cancellation && request.state !== 'cancelled'"
					:text="CANCELLATIONS[request.cancellation].name"
					:variant="CANCELLATIONS[request.cancellation].variant"
					noClose />
			</p>
			<NcNoteCard v-if="rejected" type="error" :heading="`Rechazada por ${rejected.actor.name}`">
				{{ rejected.note }}
			</NcNoteCard>
			<NcNoteCard v-if="notConfirmed" type="warning" :heading="`Anulación no confirmada por ${notConfirmed.actor.name}`">
				{{ notConfirmed.note }}
			</NcNoteCard>
			<p v-if="request.decider" class="rh-hint">
				{{ deciderText(request.decider) }}
			</p>
			<dl class="rh-record">
				<template v-if="request.person.uid !== viewer">
					<dt>Persona</dt>
					<dd>{{ request.person.name }}</dd>
				</template>
				<dt>Tipo de permiso</dt>
				<dd>{{ typeName(request) }}</dd>
				<template v-if="request.relationship">
					<dt>Parentesco</dt>
					<dd>{{ RELATIONSHIPS[request.relationship] }}</dd>
				</template>
				<dt>Fechas</dt>
				<dd>{{ rangeText(request) }}</dd>
				<dt>Días contados</dt>
				<dd>{{ number(request.days) }} {{ quantityWord(request.days, request.unit, request.measure) }}</dd>
				<template v-if="request.adjustedDays !== null">
					<dt>Días ajustados por Recursos Humanos</dt>
					<dd>{{ number(request.adjustedDays) }} {{ quantityWord(request.adjustedDays, request.unit, request.measure) }}</dd>
				</template>
				<template v-if="request.folio !== null">
					<dt>Folio</dt>
					<dd>{{ request.folio }}</dd>
				</template>
				<template v-if="request.outsideDocument">
					<dt>Decisión externa</dt>
					<dd>Documento N° {{ request.outsideDocument.number }} del {{ longDay(request.outsideDocument.date) }}</dd>
				</template>
				<dt>Se cuentan</dt>
				<dd>{{ runs(request.counted) || 'ninguno' }}</dd>
				<template v-if="request.skipped.length > 0">
					<dt>No se cuentan</dt>
					<dd>{{ runs(request.skipped.map((day) => day.date)) }}</dd>
				</template>
				<template v-if="request.available.length > 0">
					<dt>Disponible</dt>
					<dd class="rh-number">
						<div v-for="line in afterwards(request)" :key="line.year">
							{{ line.year }}: {{ number(line.before) }} → {{ number(line.after) }}
						</div>
						<span class="rh-hint">El saldo cambia cuando Recursos Humanos la registra.</span>
					</dd>
				</template>
				<template v-if="request.writtenSignature">
					<dt>Firma escrita</dt>
					<dd>{{ request.writtenSignature.givenNames }} {{ request.writtenSignature.surnames }}</dd>
				</template>
				<template v-if="request.comment">
					<dt>Comentario</dt>
					<dd>«{{ request.comment }}»</dd>
				</template>
			</dl>
			<NcNoteCard v-for="warning in request.warnings" :key="warning" type="warning">
				{{ warning }}
			</NcNoteCard>
			<AlsoAbsent :absences="request.overlap" />
			<div v-if="withdrawable || canCancel" class="rh-actions">
				<p class="rh-hint">
					{{ withdrawable
						? 'Si desistes, la solicitud se cierra sin tocar tu saldo y quien la decide recibe un aviso.'
						: 'Quien decide tus solicitudes confirma la anulación y Recursos Humanos la registra: recién ahí vuelven tus días.' }}
				</p>
				<p v-if="error" class="rh-error">
					{{ error }}
				</p>
				<NcButton
					v-if="withdrawable"
					variant="secondary"
					:disabled="busy"
					@click="act('withdrawal')">
					Desistir
				</NcButton>
				<NcButton
					v-else
					variant="secondary"
					:disabled="busy"
					@click="act('cancellation')">
					Pedir anulación
				</NcButton>
			</div>
			<div v-if="request.folio !== null" class="rh-actions">
				<p class="rh-hint">
					El comprobante en PDF, con el recorrido y las líneas para firmar, para la carpeta de personal.
				</p>
				<p v-if="receiptError" class="rh-error">
					{{ receiptError }}
				</p>
				<NcButton variant="secondary" :disabled="downloading" @click="receipt">
					Comprobante
				</NcButton>
			</div>
			<h3>Normativa aplicada</h3>
			<ul class="rh-norms">
				<li v-for="rule in request.ruleVersions" :key="`${rule.rule}/${rule.version}`">
					<strong>{{ rule.title }}</strong> · versión {{ rule.version }} · {{ rule.summary }}
					<span class="rh-hint">{{ rule.basis }}{{ rule.establishmentRule ? ' · regla del establecimiento' : '' }} · vigente desde el {{ longDay(rule.from) }}</span>
				</li>
			</ul>
			<p class="rh-hint">
				La versión de cada regla con que se contó esta solicitud.
			</p>
			<h3>Recorrido</h3>
			<ol class="rh-trail">
				<li v-for="(step, index) in request.trail" :key="index">
					<div>
						<strong>{{ stepText(step) }}</strong> · {{ step.actor.name }}
					</div>
					<div class="rh-hint">
						{{ stamp(step.at) }}<template v-if="step.delegation">
							· {{ delegationText(step.delegation) }}
						</template>
					</div>
					<div v-if="step.kind === 'asked' && askedMarks(request)" class="rh-hint">
						{{ askedMarks(request) }}
					</div>
					<div v-if="step.kind === 'adjusted'">
						A {{ number(step.days) }} {{ quantityWord(step.days, request.unit, request.measure) }} · la app contó {{ number(request.days) }}
					</div>
					<div v-if="step.note">
						{{ step.note }}
					</div>
				</li>
			</ol>
		</div>
	</NcAppSidebar>
</template>

<script>
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import AlsoAbsent from './AlsoAbsent.vue'
import { ocsDownload, ocsPost, refusal } from './api.js'
import { asDay, longDay, number, quantityWord, runs } from './days.js'
import { stamp } from './people.js'
import { afterwards, askedMarks, cancellable, cancellationRefusal, CANCELLATIONS, deciderText, delegationText, LATE, rangeText, rejection, RELATIONSHIPS, STATES, stepText, typeName } from './requests.js'

/**
 * A Request's sidebar (recursos-humanos#6): its state and its Cancellation's, the reason of a
 * rejection or of a Cancellation not confirmed, its days and those HR adjusted, its folio, who
 * decides it, the Rule versions it was counted with and its trail. The person Withdraws it
 * («Desistir») or asks for its Cancellation («Pedir anulación») here (recursos-humanos#8), and
 * whoever reads a Registered Request downloads its Receipt («Comprobante», #21).
 */
export default {
	name: 'RequestSidebar',
	components: { AlsoAbsent, NcAppSidebar, NcButton, NcChip, NcNoteCard },
	props: {
		request: { type: Object, required: true },
		/** The signed-in account, which reads «Persona» only on someone else's Request. */
		viewer: { type: String, required: true },
	},

	emits: ['close', 'changed'],
	setup: () => ({ CANCELLATIONS, LATE, RELATIONSHIPS, STATES, afterwards, askedMarks, deciderText, delegationText, longDay, number, quantityWord, rangeText, runs, stamp, stepText, typeName }),
	data: () => ({
		busy: false,
		/** The last refusal of «Desistir» or «Pedir anulación». */
		error: '',
		downloading: false,
		/** Why «Comprobante» did not download. */
		receiptError: '',
	}),

	computed: {
		rejected() {
			return rejection(this.request)
		},

		notConfirmed() {
			return cancellationRefusal(this.request)
		},

		withdrawable() {
			return this.request.person.uid === this.viewer && this.request.state === 'pending'
		},

		canCancel() {
			return this.request.person.uid === this.viewer && cancellable(this.request, asDay(new Date()))
		},
	},

	methods: {
		/** «Comprobante»: the Receipt PDF of a Registered Request (recursos-humanos#21). */
		async receipt() {
			this.downloading = true
			this.receiptError = ''
			try {
				await ocsDownload(`requests/${this.request.id}/receipt`, `Comprobante folio ${this.request.folio}.pdf`)
			} catch {
				this.receiptError = 'No se pudo descargar el comprobante.'
			} finally {
				this.downloading = false
			}
		},

		/**
		 * «Desistir» or «Pedir anulación»: the Request as it is after it.
		 *
		 * @param path
		 */
		async act(path) {
			this.busy = true
			this.error = ''
			try {
				this.$emit('changed', (await ocsPost(`requests/${this.request.id}/${path}`)).request)
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.'
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.rh-chips {
	display: flex;
	flex-wrap: wrap;
	gap: var(--default-grid-baseline);
	margin: 0 0 calc(var(--default-grid-baseline) * 2);
}

.rh-actions {
	margin-block: calc(var(--default-grid-baseline) * 3);
}

.rh-norms {
	padding-inline-start: calc(var(--default-grid-baseline) * 5);
	list-style: disc;
}

.rh-norms li + li {
	margin-top: calc(var(--default-grid-baseline) * 2);
}

.rh-norms .rh-hint {
	display: block;
}
</style>
