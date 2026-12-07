<template>
	<section>
		<h3>Grupos con vista general</h3>
		<p class="rh-hint">
			Sus integrantes ven «Personal» completo, con los días, las solicitudes y los saldos de todas las personas, y sus totales, sin poder cambiar nada. Solo un administrador de Nextcloud los elige.
		</p>
		<NcLoadingIcon v-if="state === 'loading'" />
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
				<NcButton variant="primary" type="submit" :disabled="saving">
					Guardar grupos
				</NcButton>
			</div>
		</form>
	</section>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { ocsGet, ocsPost, refusal } from './api.js'

/** «Ajustes › Grupos con vista general» (recursos-humanos#15): a Nextcloud administrator picks the Overview groups among Nextcloud's groups. */
export default {
	name: 'OverviewGroupsSection',
	components: { NcButton, NcLoadingIcon, NcNoteCard, NcSelect },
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
