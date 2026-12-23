<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -->
<!-- The written signature's two fields (CONTEXT.md), on every form that makes a Request. -->
<template>
	<NcTextField
		:modelValue="givenNames"
		label="Nombres"
		maxlength="200"
		required
		@update:modelValue="$emit('update:givenNames', $event)" />
	<NcTextField
		:modelValue="surnames"
		label="Apellidos"
		maxlength="200"
		required
		@update:modelValue="$emit('update:surnames', $event)" />
</template>

<script>
import NcTextField from '@nextcloud/vue/components/NcTextField'

export default {
	name: 'WrittenSignature',
	components: { NcTextField },
	props: {
		givenNames: {
			type: String,
			required: true,
		},

		surnames: {
			type: String,
			required: true,
		},
	},

	emits: ['update:givenNames', 'update:surnames'],
}
</script>
