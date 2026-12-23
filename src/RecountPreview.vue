<template>
	<NcNoteCard type="info" heading="Recálculo">
		<ul v-if="lines.length > 0" class="rh-recount">
			<li v-for="line in lines" :key="`${line.year}/${line.leaveType}`" class="rh-number">
				{{ recountText(line) }}
			</li>
		</ul>
		<p v-else>
			No cambia ningún saldo.
		</p>
		<p class="rh-hint">
			Nada se escribe hasta que confirmes.
		</p>
	</NcNoteCard>
</template>

<script>
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { recountText } from './ledger.js'

/**
 * The Recount of a start date or prior public service correction, or a Regime change (#18), year by year, as the API
 * previews it before HR confirms the change.
 */
export default {
	name: 'RecountPreview',
	components: { NcNoteCard },
	props: {
		/** The API's Recount lines, oldest year first. */
		lines: { type: Array, required: true },
	},

	setup: () => ({ recountText }),
}
</script>

<style scoped>
.rh-recount {
	margin: 0;
	padding: 0;
	list-style: none;
}
</style>
