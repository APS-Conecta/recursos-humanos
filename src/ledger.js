// How the screens write Leave types, Balances and Movements (CONTEXT.md, the mockup).

import { mdiBabyCarriage, mdiBeach, mdiBriefcaseOutline, mdiCalendarAccountOutline, mdiCashRemove, mdiFlowerOutline, mdiRing, mdiSchoolOutline } from './icons.js'

/** Each Legal leave type's icon, by its API value, in the order the app lists them. */
const ICONS = {
	annualLeave: mdiBeach,
	administrativeDay: mdiBriefcaseOutline,
	training: mdiSchoolOutline,
	unpaidLeave: mdiCashRemove,
	marriage: mdiRing,
	bereavement: mdiFlowerOutline,
	birth: mdiBabyCarriage,
}

/** A Leave type's icon: a Legal one's own, a calendar for every Local one. */
export const typeIcon = (leaveType) => ICONS[leaveType] ?? mdiCalendarAccountOutline

/** Where a Leave type comes in a list: the Legal ones in the app's order, then the Local ones. */
export const typeRank = (leaveType) => (leaveType in ICONS ? Object.keys(ICONS).indexOf(leaveType) : Object.keys(ICONS).length)

/** What each kind of Movement is called. */
export const MOVEMENT_KINDS = {
	grant: 'Concesión anual',
	serviceRise: 'Concesión por años de servicio',
	use: 'Uso',
	cancellation: 'Anulación',
	initialLoad: 'Carga inicial',
	yearClose: 'Cierre de año',
}

/** Who wrote a Movement: its account, or the app on its own. */
export const author = (movement) => movement.actor?.name ?? 'Automático (la app)'

/** 179 → 14 años y 11 meses. */
export function serviceText(months) {
	const years = Math.floor(months / 12)
	const rest = months % 12
	const parts = []
	if (years > 0 || rest === 0) {
		parts.push(`${years} ${years === 1 ? 'año' : 'años'}`)
	}
	if (rest > 0) {
		parts.push(`${rest} ${rest === 1 ? 'mes' : 'meses'}`)
	}
	return parts.join(' y ')
}
