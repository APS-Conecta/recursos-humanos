<template>
	<section>
		<h3>Totales</h3>
		<p class="rh-hint">
			Los días de cada tipo de permiso según las fechas de cada solicitud: pedidos (todas menos las desistidas), aprobados (con los registrados), registrados y pendientes de decisión. Las licencias médicas no se cuentan.
		</p>
		<div class="rh-filters">
			<NcSelect
				v-model="period"
				inputLabel="Periodo"
				:options="PERIODS"
				:reduce="(option) => option.id"
				:clearable="false" />
			<NcSelect
				v-model="jefatura"
				inputLabel="Jefatura directa"
				:options="jefaturas"
				label="name"
				:reduce="(option) => option.uid"
				placeholder="Todas" />
		</div>
		<NcLoadingIcon v-if="state === 'loading'" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudieron cargar los totales. Recarga la página.
		</NcNoteCard>
		<div v-else class="rh-table-wrap">
			<table class="rh-table rh-totals">
				<caption class="rh-hint">
					Del {{ longDay(range.from) }} al {{ longDay(range.to) }}
				</caption>
				<thead>
					<tr>
						<th>Tipo de permiso</th>
						<th>Pedidos</th>
						<th>Aprobados</th>
						<th>Registrados</th>
						<th>Pendientes</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="total in totals" :key="total.leaveType">
						<td>{{ total.leaveTypeTitle }}<span v-if="total.measure === 'hours'" class="rh-hint"> (horas)</span></td>
						<td class="rh-number">
							{{ number(total.asked) }}
						</td>
						<td class="rh-number">
							{{ number(total.approved) }}
						</td>
						<td class="rh-number">
							{{ number(total.registered) }}
						</td>
						<td class="rh-number">
							{{ number(total.pending) }}
						</td>
					</tr>
				</tbody>
			</table>
		</div>
	</section>
</template>

<script>
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { ocsGet } from './api.js'
import { longDay, number } from './days.js'

/** The periods the totals cover, by the API's value. */
const PERIODS = [{ id: 'month', label: 'Este mes' }, { id: 'year', label: 'Este año' }]

/**
 * «Personal › Totales» (recursos-humanos#15, stories 70, 75): the days of each Leave type in the
 * current month or year, asked, approved, registered and pending, for every person or a
 * Jefatura's people.
 */
export default {
	name: 'StaffTotals',
	components: { NcLoadingIcon, NcNoteCard, NcSelect },
	props: {
		/** «Personal»'s entries, whose Jefaturas the filter offers. */
		people: { type: Array, required: true },
	},

	setup: () => ({ PERIODS, longDay, number }),
	data: () => ({
		state: 'loading',
		period: 'month',
		/** The Jefatura's uid, null for everyone. */
		jefatura: null,
		range: { from: '', to: '' },
		totals: [],
	}),

	computed: {
		/** Every Jefatura someone in «Personal» has, by name. */
		jefaturas() {
			const jefaturas = new Map()
			for (const person of this.people) {
				if (person.jefatura) {
					jefaturas.set(person.jefatura.uid, person.jefatura)
				}
			}
			return [...jefaturas.values()].sort((a, b) => a.name.localeCompare(b.name, 'es'))
		},
	},

	watch: {
		period() {
			this.load()
		},

		jefatura() {
			this.load()
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		async load() {
			this.state = 'loading'
			try {
				const { from, to, totals } = await ocsGet('totals', { period: this.period, ...(this.jefatura ? { jefatura: this.jefatura } : {}) })
				this.range = { from, to }
				this.totals = totals
				this.state = 'ready'
			} catch {
				this.state = 'failed'
			}
		},
	},
}
</script>

<style scoped>
.rh-filters {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 3);
	margin-block: calc(var(--default-grid-baseline) * 2);
}

.rh-totals caption {
	text-align: start;
}

.rh-totals tbody tr {
	cursor: default;
}
</style>
