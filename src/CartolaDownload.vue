<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="rh-cartola">
		<NcSelect
			v-model="year"
			inputLabel="Año de la cartola"
			:options="years"
			:clearable="false" />
		<NcButton variant="secondary" :disabled="downloading" @click="download">
			Descargar cartola
		</NcButton>
		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { ocsDownload } from './api.js'

/**
 * «Descargar cartola» (recursos-humanos#124): the Cartola de días of a year the viewer picks, from
 * the start date's year to this year, for «Mis días» and the person sidebar.
 */
export default {
	name: 'CartolaDownload',
	components: { NcButton, NcNoteCard, NcSelect },

	props: {
		/** The person's record, as the API reads it. */
		person: { type: Object, required: true },
	},

	data() {
		return {
			year: this.person.days.year,
			downloading: false,
			error: '',
		}
	},

	computed: {
		/** Newest first. */
		years() {
			const first = Number(this.person.startDate.slice(0, 4))
			return Array.from({ length: Math.max(0, this.person.days.year - first + 1) }, (_, back) => this.person.days.year - back)
		},
	},

	methods: {
		async download() {
			this.downloading = true
			this.error = ''
			try {
				await ocsDownload(`people/${encodeURIComponent(this.person.uid)}/cartola?year=${this.year}`, `Cartola de días ${this.year}.pdf`)
			} catch {
				this.error = 'No se pudo descargar la cartola. Inténtalo de nuevo.'
			} finally {
				this.downloading = false
			}
		},
	},
}
</script>

<style scoped>
.rh-cartola {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block: calc(var(--default-grid-baseline) * 3);
}
</style>
