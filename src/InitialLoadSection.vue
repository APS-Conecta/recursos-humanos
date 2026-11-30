<template>
	<section>
		<h3>Carga inicial</h3>
		<p class="rh-hint">
			Carga de una vez, desde Excel, las fichas y los saldos de hoy. Descarga la planilla, que trae una fila por cada cuenta que aún no tiene ficha, complétala y súbela: la app revisa cada fila y te muestra las aceptadas y las rechazadas con su motivo. Nada se guarda hasta que pulses «Guardar».
		</p>
		<div class="rh-actions">
			<NcButton variant="secondary" :disabled="downloading" @click="download">
				Descargar planilla
			</NcButton>
			<NcButton variant="secondary" :disabled="checking || saving" @click="$refs.file.click()">
				Subir planilla
			</NcButton>
			<input ref="file"
				class="rh-file"
				type="file"
				accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
				@change="pick">
		</div>
		<p v-if="error" class="rh-error">
			{{ error }}
		</p>
		<NcLoadingIcon v-if="checking" />
		<template v-else-if="rows">
			<p v-if="saved !== null">
				{{ saved === 1 ? 'Se guardó 1 ficha.' : `Se guardaron ${saved} fichas.` }}
			</p>
			<p v-else>
				{{ rows.length === 0 ? 'La planilla no trae filas completadas.' : `${accepted} de ${rows.length} filas aceptadas.` }}
			</p>
			<ul class="rh-load">
				<li v-for="row in rows" :key="row.row">
					<strong>Fila {{ row.row }} · {{ row.name ?? row.uid }}</strong>
					<span v-if="row.rut" class="rh-hint"> · {{ row.rut }}</span>
					<div v-if="row.reason" class="rh-error">
						{{ row.reason }}
					</div>
					<div v-else class="rh-hint">
						{{ saved === null ? 'Aceptada' : 'Guardada' }}{{ balancesText(row) }}
					</div>
				</li>
			</ul>
			<div v-if="saved === null">
				<NcButton variant="primary" :disabled="saving || accepted === 0" @click="save">
					Guardar
				</NcButton>
			</div>
		</template>
	</section>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { ocsFile, ocsPost, refusal } from './api.js'
import { number } from './days.js'

/**
 * «Ajustes › Carga inicial» (recursos-humanos#19): HR downloads the Excel template, uploads it
 * filled, reads every row accepted or refused with its reason, and only «Guardar» saves the
 * accepted ones (InitialLoad).
 */
export default {
	name: 'InitialLoadSection',
	components: { NcButton, NcLoadingIcon },
	data: () => ({
		/** The picked workbook, sent again on «Guardar». */
		file: null,
		/** The checked rows, null before an upload. */
		rows: null,
		/** How many records «Guardar» saved, null before it. */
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
				const link = window.document.createElement('a')
				link.href = window.URL.createObjectURL(await ocsFile('initial-load/template'))
				link.download = 'carga-inicial.xlsx'
				link.click()
				window.URL.revokeObjectURL(link.href)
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
				this.rows = (await ocsPost('initial-load/preview', this.form())).rows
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
				const { rows, saved } = await ocsPost('initial-load', this.form())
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
