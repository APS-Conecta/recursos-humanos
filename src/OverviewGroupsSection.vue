<template>
	<section>
		<h3>Grupos con vista general</h3>
		<p class="rh-hint">
			Sus integrantes ven «Personal» completo, con los días, las solicitudes y los saldos de todas las personas, y sus totales, sin poder cambiar nada. Solo un administrador de Nextcloud los elige.
		</p>
		<Spinner v-if="state === 'loading'" label="Cargando los grupos con vista general…" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudieron cargar los grupos. Recarga la página.
		</NcNoteCard>
		<form v-else class="rh-overview" @submit.prevent="save">
			<NcSelect
				v-model="picked"
				inputLabel="Grupos"
				:options="choices"
				label="name"
				:reduce="(group) => group.id"
				multiple
				placeholder="Ninguno: solo Recursos Humanos ve a todas las personas" />
			<p v-if="error" class="rh-error">
				{{ error }}
			</p>
			<p v-if="saved" class="rh-hint">
				Guardado.
			</p>
			<div>
				<BusyButton variant="primary" type="submit" :busy="saving">
					Guardar grupos
				</BusyButton>
			</div>
		</form>
	</section>
</template>

<script>
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import BusyButton from './BusyButton.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { Spinner } from './aps/spinner.js'

/** «Ajustes › Grupos con vista general» (recursos-humanos#15): a Nextcloud administrator picks the Overview groups among Nextcloud's groups. */
export default {
	name: 'OverviewGroupsSection',
	components: { BusyButton, NcNoteCard, NcSelect, Spinner },
	data: () => ({
		state: 'loading',
		/** Every Nextcloud group, {id, name}. */
		choices: [],
		/** The Overview groups' ids. */
		picked: [],
		error: '',
		saving: false,
		saved: false,
	}),

	async mounted() {
		try {
			this.show(await ocsGet('settings/overview-groups'))
			this.state = 'ready'
		} catch {
			this.state = 'failed'
		}
	},

	methods: {
		show({ groups, choices }) {
			this.choices = choices
			this.picked = groups.map((group) => group.id)
		},

		async save() {
			this.saving = true
			this.error = ''
			this.saved = false
			try {
				this.show(await ocsPost('settings/overview-groups', { groups: this.picked }))
				this.saved = true
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudieron guardar los grupos. Inténtalo de nuevo.'
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.rh-overview {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	max-width: 480px;
}
</style>
