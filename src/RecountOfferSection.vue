<template>
	<div>
		<Spinner v-if="state === 'loading'" label="Cargando el recálculo por normativa con fecha pasada…" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudo cargar el recálculo por normativa con fecha pasada. Recarga la página.
		</NcNoteCard>
		<template v-else>
			<NcNoteCard v-if="open" type="warning" heading="Recálculo por normativa con fecha pasada">
				<p>
					Llegaron versiones de la norma que rigen desde el {{ longDay(open.from) }}: {{ versionsText(open) }}.
					Este recálculo cuenta otra vez, con la normativa vigente, las concesiones y las solicitudes registradas desde esa fecha, sin tocar los años cerrados. Las solicitudes aún no registradas se cuentan al registrarlas.
				</p>
				<Spinner v-if="linesState === 'loading'" label="Cargando los saldos que cambian…" />
				<ul v-else-if="lines.length > 0" class="rh-recount">
					<li v-for="line in lines" :key="`${line.uid}/${line.year}/${line.leaveType}`" class="rh-number">
						<strong>{{ line.name }}</strong> · {{ recountText(line) }}
					</li>
				</ul>
				<p v-else-if="linesState === 'ready'">
					No cambia ningún saldo.
				</p>
				<form class="rh-offer" @submit.prevent="settle('confirmation')">
					<NcTextField v-model="reason" label="Motivo" />
					<p v-if="error" class="rh-error">
						{{ error }}
					</p>
					<p class="rh-hint">
						Nada se escribe hasta que confirmes. Descartarlo no escribe nada; ambos quedan en el historial con su motivo.
					</p>
					<div class="rh-actions">
						<BusyButton
							variant="primary"
							type="submit"
							:busy="saving === 'confirmation'"
							:disabled="saving !== ''">
							Confirmar recálculo
						</BusyButton>
						<BusyButton
							variant="secondary"
							:busy="saving === 'dismissal'"
							:disabled="saving !== ''"
							@click="settle('dismissal')">
							Descartar
						</BusyButton>
					</div>
				</form>
			</NcNoteCard>
			<template v-if="settled.length > 0">
				<h4>Recálculos por normativa con fecha pasada</h4>
				<ul class="rh-settled">
					<li v-for="offer in settled" :key="offer.id">
						<strong>{{ offer.state === 'confirmed' ? 'Confirmado' : 'Descartado' }}</strong>
						por {{ offer.settledBy.name }} el {{ stamp(offer.settledAt) }}: «{{ offer.reason }}»
						<div class="rh-hint">
							Desde el {{ longDay(offer.from) }}: {{ versionsText(offer) }}
						</div>
					</li>
				</ul>
			</template>
		</template>
	</div>
</template>

<script>
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import BusyButton from './BusyButton.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { Spinner } from './aps/spinner.js'
import { longDay } from './days.js'
import { recountText } from './ledger.js'
import { stamp } from './people.js'

/**
 * «Ajustes › Normativa»'s Recount offers (#47): the open one, with its Recount by person, year
 * and Leave type, which HR confirms or dismisses with a reason; and the settled ones, with who
 * settled them, when and why.
 */
export default {
	name: 'RecountOfferSection',
	components: { BusyButton, NcNoteCard, NcTextField, Spinner },
	emits: ['settled'],
	setup: () => ({ longDay, recountText, stamp }),
	data: () => ({
		state: 'loading',
		/** Every Recount offer, newest first (GET recount-offers). */
		offers: [],
		/** The open Recount offer's Recount lines. */
		linesState: 'loading',
		lines: [],
		reason: '',
		error: '',
		/** The settling on its way, as settle() takes it, or ''. */
		saving: '',
	}),

	computed: {
		open() {
			return this.offers.find((offer) => offer.state === 'open') ?? null
		},

		settled() {
			return this.offers.filter((offer) => offer.state !== 'open')
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		async load() {
			try {
				this.offers = (await ocsGet('recount-offers')).offers
				this.state = 'ready'
			} catch {
				this.state = 'failed'
				return
			}
			this.linesState = 'loading'
			this.lines = []
			if (this.open) {
				try {
					this.lines = (await ocsGet(`recount-offers/${this.open.id}/recount`)).recount
					this.linesState = 'ready'
				} catch (error) {
					this.linesState = 'failed'
					this.error = refusal(error) ?? 'No se pudo cargar el recálculo. Recarga la página.'
				}
			}
		},

		/**
		 * «Confirmar recálculo» or «Descartar», each with the reason.
		 *
		 * @param how
		 */
		async settle(how) {
			this.saving = how
			this.error = ''
			try {
				await ocsPost(`recount-offers/${this.open.id}/${how}`, { reason: this.reason })
				this.reason = ''
				this.$emit('settled')
				await this.load()
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.'
			} finally {
				this.saving = ''
			}
		},

		/**
		 * The versions a Recount offer covers in a line: «Capacitación (versión 2, desde el 1 ene 2027)».
		 *
		 * @param offer
		 */
		versionsText(offer) {
			return offer.versions.map((version) => `${version.title} (versión ${version.version}, desde el ${longDay(version.from)})`).join(', ')
		},
	},
}
</script>

<style scoped>
.rh-recount,
.rh-settled {
	margin: 0;
	padding: 0;
	list-style: none;
}

.rh-settled li {
	padding-block: var(--default-grid-baseline);
}

.rh-offer {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	max-width: 420px;
	margin-block: calc(var(--default-grid-baseline) * 3);
}

.rh-actions {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}
</style>
