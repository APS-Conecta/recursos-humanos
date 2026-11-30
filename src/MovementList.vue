<template>
	<ol class="rh-ledger">
		<li v-for="movement in movements" :key="movement.id" class="rh-ledger__row">
			<span class="rh-hint rh-number">{{ longDay(movement.date) }}</span>
			<span><strong>{{ MOVEMENT_KINDS[movement.kind] }}</strong> · {{ movement.leaveTypeTitle }} {{ movement.period }}</span>
			<span class="rh-ledger__quantity rh-number">{{ signed(movement.quantity) }}</span>
			<span class="rh-ledger__why rh-hint">
				{{ author(movement) }} · {{ movement.reason }}
			</span>
			<span v-if="movement.ruleVersion" class="rh-ledger__why rh-hint">
				Norma: {{ movement.ruleVersion.title }}, versión {{ movement.ruleVersion.version }}
			</span>
		</li>
	</ol>
</template>

<script>
import { longDay, number } from './days.js'
import { MOVEMENT_KINDS, author } from './ledger.js'

/**
 * A person's Movements, newest first, as the API lists them: each with its date, kind, Leave type
 * and period, quantity with its sign, who wrote it and why, and the Rule version it cites. The
 * person sidebar's «Movimientos» and «Mis días» (#15, story 23) show it.
 */
export default {
	name: 'MovementList',
	props: {
		movements: { type: Array, required: true },
	},
	setup: () => ({ MOVEMENT_KINDS, author, longDay }),
	methods: {
		/** A Movement's quantity with its sign: +15, −0,5. */
		signed(quantity) {
			return quantity > 0 ? `+${number(quantity)}` : quantity < 0 ? `−${number(-quantity)}` : '0'
		},
	},
}
</script>

<style scoped>
.rh-ledger {
	margin: calc(var(--default-grid-baseline) * 3) 0;
	padding: 0;
	list-style: none;
}

.rh-ledger__row {
	display: grid;
	grid-template-columns: auto minmax(0, 1fr) auto;
	gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 3);
	padding-block: calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border);
}

.rh-ledger__quantity {
	font-weight: bold;
	text-align: end;
}

.rh-ledger__why {
	grid-column: 2 / -1;
}
</style>
