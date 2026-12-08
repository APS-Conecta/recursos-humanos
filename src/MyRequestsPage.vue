<template>
	<div class="rh-page">
		<h2>Mis solicitudes</h2>
		<p class="rh-hint">
			Cada solicitud, en qué va y quién la decidió. El saldo cambia recién cuando Recursos Humanos la registra.
		</p>
		<NcLoadingIcon v-if="state === 'loading'" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudieron cargar tus solicitudes. Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<NcEmptyContent
			v-else-if="requests.length === 0"
			name="Todavía no tienes solicitudes"
			description="Cuando pidas días, aquí verás cada solicitud y en qué va.">
			<template #icon>
				<NcIconSvgWrapper :path="mdiFormatListBulleted" />
			</template>
		</NcEmptyContent>
		<template v-else>
			<NcRadioGroup v-model="filter" label="Mostrar" hideLabel>
				<NcRadioGroupButton
					v-for="option in FILTERS"
					:key="option.id"
					:value="option.id"
					:label="option.name" />
			</NcRadioGroup>
			<p v-if="shown.length === 0" class="rh-hint">
				Ninguna solicitud en «{{ FILTERS.find((option) => option.id === filter).name }}».
			</p>
			<ul v-else class="rh-requests">
				<NcListItem
					v-for="request in shown"
					:key="request.id"
					:name="typeName(request)"
					:active="request.id === selected"
					@click.prevent="$emit('open', request)">
					<template #icon>
						<NcIconSvgWrapper :path="typeIcon(request.leaveType)" />
					</template>
					<template #subname>
						{{ rangeText(request) }} · {{ number(request.days) }} {{ quantityWord(request.days, request.unit, request.measure) }}
					</template>
					<template #details>
						<NcChip
							v-if="request.late"
							:text="LATE.name"
							:variant="LATE.variant"
							noClose />
						<NcChip :text="STATES[request.state].name" :variant="STATES[request.state].variant" noClose />
					</template>
				</NcListItem>
			</ul>
		</template>
	</div>
</template>

<script>
import NcChip from '@nextcloud/vue/components/NcChip'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import { ocsGet } from './api.js'
import { number, quantityWord } from './days.js'
import { mdiFormatListBulleted } from './icons.js'
import { typeIcon } from './ledger.js'
import { FILTERS, LATE, rangeText, STATES, typeName } from './requests.js'

/**
 * «Mis solicitudes» (recursos-humanos#6): the person's own Requests, newest first, filtered by
 * where they are (recursos-humanos#8); one opens in its sidebar.
 */
export default {
	name: 'MyRequestsPage',
	components: { NcChip, NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard, NcRadioGroup, NcRadioGroupButton },
	props: {
		/** The id of the Request whose sidebar is open. */
		selected: { type: Number, default: null },
		/** Bumped when a Request changes, to read the list again. */
		version: { type: Number, default: 0 },
	},

	emits: ['open'],
	setup: () => ({ FILTERS, LATE, STATES, mdiFormatListBulleted, number, quantityWord, rangeText, typeIcon, typeName }),
	data: () => ({
		state: 'loading',
		requests: [],
		/** The FILTERS option shown. */
		filter: 'all',
	}),

	computed: {
		shown() {
			const states = FILTERS.find((option) => option.id === this.filter).states
			return states === null ? this.requests : this.requests.filter((request) => states.includes(request.state))
		},
	},

	watch: {
		version: 'load',
	},

	mounted() {
		this.load()
	},

	methods: {
		async load() {
			try {
				this.requests = (await ocsGet('requests')).requests
				this.state = 'ready'
			} catch {
				this.state = 'failed'
			}
		},
	},
}
</script>

<style scoped>
.rh-requests {
	max-width: 720px;
	margin-block: calc(var(--default-grid-baseline) * 3);
	padding: 0;
}
</style>
