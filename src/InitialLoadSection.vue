<template>
	<section>
		<h3>{{ title }}</h3>
		<p class="rh-hint">
			{{ hint }}
		</p>
		<div class="rh-actions">
			<BusyButton
				v-if="template"
				variant="secondary"
				:busy="downloading"
				@click="download">
				Descargar planilla
			</BusyButton>
			<NcButton variant="secondary" :disabled="checking || saving" @click="$refs.file.click()">
				Subir planilla
			</NcButton>
			<input
				ref="file"
				class="rh-file"
				type="file"
				accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
				@change="pick">
		</div>
		<p v-if="error" class="rh-error">
			{{ error }}
		</p>
		<Spinner v-if="checking" label="Revisando la planilla…" />
		<template v-else-if="rows">
			<p v-if="saved !== null">
				{{ saved === 1 ? 'Se guardó 1 ficha.' : `Se guardaron ${saved} fichas.` }}
			</p>
			<p v-else>
				{{ rows.length === 0 ? 'La planilla no trae cambios.' : `${accepted} de ${rows.length} filas aceptadas.` }}
			</p>
			<ul class="rh-load">
				<li v-for="row in rows" :key="row.row">
					<strong>Fila {{ row.row }} · {{ row.name ?? row.uid }}</strong>
					<div v-if="row.reason" class="rh-error">
						{{ row.reason }}
					</div>
					<div v-else class="rh-hint">
						{{ saved === null ? 'Aceptada' : 'Guardada' }}{{ jefaturaText(row) }}{{ balancesText(row) }}
					</div>
					<RecountPreview v-if="saved === null && row.reason === null && row.recount.length > 0" :lines="row.recount" />
				</li>
			</ul>
			<div v-if="saved === null">
				<BusyButton
					variant="primary"
					:busy="saving"
					:disabled="accepted === 0"
					@click="save">
					Guardar
				</BusyButton>
			</div>
		</template>
	</section>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import BusyButton from './BusyButton.vue'
import RecountPreview from './RecountPreview.vue'
import { ocsDownload, ocsPost, refusal } from './api.js'
import { Spinner } from './aps/spinner.js'
import { number } from './days.js'

/**
 * «Ajustes › Carga inicial» (recursos-humanos#19) and «Ajustes › Planilla de respaldo» (#20): HR
 * downloads the Excel template (the Initial load's alone), uploads it or the Record sheet
 * corrected, reads every changed row, accepted with its Recount or refused with its reason, and
 * only «Guardar» saves the accepted ones (InitialLoad).
 */
export default {
	name: 'InitialLoadSection',
	components: { BusyButton, NcButton, RecountPreview, Spinner },
	props: {
		title: { type: String, required: true },
		hint: { type: String, required: true },
		/** The API v1 path the upload goes to: `<route>/preview` for «Revisar», `<route>` for «Guardar». */
		route: { type: String, required: true },
		/** Whether the section offers `<route>/template`, «Descargar planilla». */
		template: { type: Boolean, default: false },
	},

	data: () => ({
		/** The picked workbook, sent again on «Guardar». */
		file: null,
		/** The checked rows, null before an upload. */
		rows: null,
		/** How many rows «Guardar» saved, null before it. */
		saved: null,
		error: '',
		downloading: false,
		checking: false,
		saving: false,
	}),

	computed: {
		accepted() {
			return this.rows.filter((row) => row.reason === null).length
		},
	},

	methods: {
		async download() {
			this.downloading = true
			this.error = ''
			try {
				await ocsDownload(`${this.route}/template`, 'carga-inicial.xlsx')
			} catch {
				this.error = 'No se pudo descargar la planilla. Inténtalo de nuevo.'
			} finally {
				this.downloading = false
			}
		},

		async pick(event) {
			this.file = event.target.files[0] ?? null
			// The same file picked again after a fix must reach change once more.
			event.target.value = ''
			if (this.file === null) {
				return
			}
			this.checking = true
			this.error = ''
			this.rows = null
			this.saved = null
			try {
				this.rows = (await ocsPost(`${this.route}/preview`, this.form())).rows
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudo revisar la planilla. Inténtalo de nuevo.'
			} finally {
				this.checking = false
			}
		},

		async save() {
			this.saving = true
			this.error = ''
			try {
				const { rows, saved } = await ocsPost(this.route, this.form())
				this.rows = rows
				this.saved = saved
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudo guardar la carga. Inténtalo de nuevo.'
			} finally {
				this.saving = false
			}
		},

		form() {
			const form = new window.FormData()
			form.append('file', this.file)
			return form
		},

		jefaturaText({ jefatura }) {
			const name = (account) => account?.name ?? 'sin jefatura directa'
			return jefatura ? ` · Jefatura directa: ${name(jefatura.before)} → ${name(jefatura.after)}` : ''
		},

		balancesText(row) {
			return row.balances.map((balance) => ` · ${balance.leaveTypeTitle} ${balance.period}: ${number(balance.balance)}`).join('')
		},
	},
}
</script>

<style scoped>
.rh-actions {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}

.rh-file {
	display: none;
}

.rh-load {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
	margin-block: calc(var(--default-grid-baseline) * 2);
}
</style>
