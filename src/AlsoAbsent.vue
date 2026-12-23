<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -->

<template>
	<NcNoteCard v-if="absences.length > 0" type="info" heading="También ausentes esos días">
		<div v-for="absence in absences" :key="absence.id">
			{{ absence.person.name }} · {{ absence.leaveTypeTitle }}, {{ rangeText(absence) }}<template v-if="absence.state === 'pending'">
				· {{ STATES.pending.name }}
			</template>
		</div>
	</NcNoteCard>
</template>

<script>
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { rangeText, STATES } from './requests.js'

/** The overlap a Request's decider reads (recursos-humanos#122): the peers away on its days, waiting ones marked. */
export default {
	name: 'AlsoAbsent',
	components: { NcNoteCard },
	props: {
		/** The Request's overlap; only its decider's answer carries one. */
		absences: { type: Array, default: () => [] },
	},

	setup: () => ({ STATES, rangeText }),
}
</script>
