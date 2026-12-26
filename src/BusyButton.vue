<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcButton :disabled="disabled || busy">
		<template v-if="busy" #icon>
			<Spinner inButton />
		</template>
		<slot />
	</NcButton>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import { Spinner } from './aps/spinner.js'

/**
 * A button whose press asks the server: while its own call is on its way (busy) it keeps its label, is disabled and
 * takes the small spinner as its icon. While another button's is, it is only disabled.
 */
export default {
	name: 'BusyButton',
	components: { NcButton, Spinner },

	props: {
		busy: { type: Boolean, required: true },
		disabled: { type: Boolean, default: false },
	},
}
</script>
