<template>
	<div class="rh-page">
		<h2>Mi equipo</h2>
		<NcLoadingIcon v-if="state === 'loading'" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudo cargar «Mi equipo». Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<NcEmptyContent
			v-else-if="people.length === 0"
			name="Sin equipo"
			description="Cuando Recursos Humanos te asigne como jefatura directa de alguien, o te nombre subrogante de una jefatura, su equipo aparece aquí.">
			<template #icon>
				<NcIconSvgWrapper :path="mdiAccountMultipleOutline" />
			</template>
		</NcEmptyContent>
		<template v-else>
			<p class="rh-hint">
				{{ people.length === 1 ? '1 persona' : `${people.length} personas` }} · saldo y disponible de {{ people[0].days.year }}
			</p>
			<div class="rh-table-wrap">
				<table class="rh-table">
					<thead>
						<tr>
							<th>Persona</th>
							<th>Feriado legal</th>
							<th>Días administrativos</th>
							<th>Por decidir</th>
							<th>Próximas ausencias</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="person in people"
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
							</td>
							<td v-for="type in TYPES" :key="type" class="rh-number">
								<template v-if="person.regime === 'estatutoAps'">
									<div>Saldo {{ number(balanceOf(person, type).balance) }}</div>
									<div class="rh-hint">
										Disponible {{ number(balanceOf(person, type).available) }}
									</div>
								</template>
								<span v-else class="rh-hint">—</span>
							</td>
							<td>
								<div v-for="request in person.pending" :key="request.id">
									{{ request.leaveTypeTitle }} · {{ rangeText(request) }}
								</div>
								<span v-if="person.pending.length === 0" class="rh-hint">—</span>
							</td>
							<td>
								<div v-for="absence in person.absences" :key="absence.id">
									{{ absence.leaveTypeTitle }} · {{ rangeText(absence) }}
								</div>
								<span v-if="person.absences.length === 0" class="rh-hint">—</span>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</template>
	</div>
</template>

<script>
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { ocsGet } from './api.js'
import { number } from './days.js'
import { mdiAccountMultipleOutline } from './icons.js'
import { cargoLine } from './people.js'
import { rangeText } from './requests.js'

/** The two Leave types «Mi equipo» shows the Saldo and Disponible of, in their columns' order. */
const TYPES = ['annualLeave', 'administrativeDay']

/**
 * «Mi equipo» (recursos-humanos#14): the Jefatura's people, or those of the Jefatura the viewer
 * stands in for, with this year's Saldo and Disponible of Annual leave and Administrative days,
 * the Requests waiting for a decision and the next absences; a Sick leave reads «Ausente». A row
 * opens the person's sidebar with their Movements.
 */
export default {
	name: 'TeamPage',
	components: { NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard },
	props: {
		/** The uid whose sidebar is open, if any. */
		selected: { type: String, default: null },
		/** Bumped after a change, to load the list again. */
		version: { type: Number, default: 0 },
	},

	emits: ['open'],
	setup: () => ({ TYPES, cargoLine, mdiAccountMultipleOutline, number, rangeText }),
	data: () => ({ state: 'loading', people: [] }),
	watch: {
		version() {
			this.load()
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		async load() {
			try {
				this.people = (await ocsGet('team')).people
				this.state = 'ready'
			} catch {
				this.state = 'failed'
			}
		},

		balanceOf(person, type) {
			return person.days.balances.find((balance) => balance.leaveType === type)
		},
	},
}
</script>
