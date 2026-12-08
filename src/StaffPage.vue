<template>
	<div class="rh-page">
		<h2>Personal</h2>
		<NcLoadingIcon v-if="state === 'loading'" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudo cargar «Personal». Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<template v-else>
			<p class="rh-hint">
				{{ summary }}
			</p>
			<NcTextField v-model="query" class="rh-search" label="Buscar por nombre, RUT o cargo" />
			<div class="rh-table-wrap">
				<table class="rh-table">
					<thead>
						<tr>
							<th>Persona</th>
							<th>RUT</th>
							<th>Régimen</th>
							<th>Años de servicio</th>
							<th>Jefatura directa</th>
							<th>Saldo · disponible {{ year }}</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="person in shown"
							:key="person.uid"
							:class="{ 'rh-selected': person.uid === selected }"
							tabindex="0"
							:aria-label="person.name"
							@click="$emit('open', person)"
							@keydown.enter="$emit('open', person)">
							<td>
								<div>{{ person.name }}</div>
								<div v-if="person.cargos.length > 0" class="rh-hint">
									{{ cargoLine(person.cargos) }}
								</div>
								<NcChip
									v-if="!person.complete"
									text="Falta completar"
									variant="warning"
									noClose />
							</td>
							<td class="rh-number">
								{{ person.rut ? dottedRut(person.rut) : '—' }}
							</td>
							<td>
								<NcChip
									v-if="person.regime"
									:text="REGIMES[person.regime]"
									:variant="person.regime === 'honorarios' ? 'warning' : 'secondary'"
									noClose />
								<span v-else>—</span>
							</td>
							<td>
								{{ person.days ? serviceText(person.days.serviceMonths) : '—' }}
							</td>
							<td>
								<span v-if="person.director" class="rh-hint">Decisión externa</span>
								<span v-else-if="person.jefatura">{{ person.jefatura.name }}</span>
								<span v-else-if="person.complete" class="rh-hint">Sin jefatura: decide el Director/a</span>
								<span v-else>—</span>
							</td>
							<td>
								<div v-for="balance in held(person)" :key="balance.leaveType">
									{{ balance.leaveTypeTitle }}: <span class="rh-number">{{ number(balance.balance) }} · {{ number(balance.available) }}</span>
								</div>
								<span v-if="held(person).length === 0">—</span>
							</td>
						</tr>
						<tr v-if="shown.length === 0">
							<td colspan="6" class="rh-hint">
								Nadie coincide con la búsqueda.
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<StaffTotals :people="people" />
		</template>
	</div>
</template>

<script>
import NcChip from '@nextcloud/vue/components/NcChip'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import StaffTotals from './StaffTotals.vue'
import { ocsGet } from './api.js'
import { textMatches } from './aps/filters.js'
import { number } from './days.js'
import { serviceText } from './ledger.js'
import { cargoLine, dottedRut, REGIMES } from './people.js'

/**
 * «Personal» for HR and the Overview groups (recursos-humanos#3, #15): every account and its
 * record with its Years of service and this year's Balances and Available days, searched by name,
 * RUT or cargo, and the totals per Leave type. Only HR's sidebar writes.
 */
export default {
	name: 'StaffPage',
	components: { NcChip, NcLoadingIcon, NcNoteCard, NcTextField, StaffTotals },
	props: {
		/** The uid whose sidebar is open, if any. */
		selected: { type: String, default: null },
		/** Bumped after a change, to load the list again. */
		version: { type: Number, default: 0 },
	},

	emits: ['open', 'loaded'],
	setup: () => ({ REGIMES, cargoLine, dottedRut, number, serviceText }),
	data: () => ({ state: 'loading', people: [], query: '' }),
	computed: {
		shown() {
			return this.people.filter((person) => textMatches(this.query, [person.name, person.givenNames, person.surnames, person.rut, person.rut && dottedRut(person.rut), ...person.cargos]))
		},

		/** The year the Balances are of: this one, as the API counts them. */
		year() {
			return this.people.find((person) => person.days)?.days.year ?? ''
		},

		summary() {
			const incomplete = this.people.filter((person) => !person.complete).length
			return `${this.people.length} ${this.people.length === 1 ? 'persona' : 'personas'} · el registro oficial del establecimiento`
				+ (incomplete > 0 ? ` · ${incomplete} con «Falta completar»` : '')
		},
	},

	watch: {
		version() {
			this.load()
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * The person's Balances of the Leave types they hold or were granted this year.
		 *
		 * @param person
		 */
		held(person) {
			return (person.days?.balances ?? []).filter((balance) => balance.granted !== 0 || balance.balance !== 0)
		},

		async load() {
			try {
				this.people = (await ocsGet('people')).people
				this.state = 'ready'
				this.$emit('loaded', this.people)
			} catch {
				this.state = 'failed'
			}
		},
	},
}
</script>

<style scoped>
.rh-search {
	max-width: 340px;
	margin-block: calc(var(--default-grid-baseline) * 2);
}
</style>
