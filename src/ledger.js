// How the screens write Leave types, Balances and Movements (CONTEXT.md, the mockup).

import { number } from './days.js'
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

/**
 * A Leave type's icon: a Legal one's own, a calendar for every Local one.
 *
 * @param leaveType
 */
export const typeIcon = (leaveType) => ICONS[leaveType] ?? mdiCalendarAccountOutline

/**
 * Where a Leave type comes in a list: the Legal ones in the app's order, then the Local ones.
 *
 * @param leaveType
 */
export const typeRank = (leaveType) => (leaveType in ICONS ? Object.keys(ICONS).indexOf(leaveType) : Object.keys(ICONS).length)

/** What each kind of Movement is called. */
export const MOVEMENT_KINDS = {
	grant: 'Concesión anual',
	serviceRise: 'Concesión por años de servicio',
	use: 'Uso',
	cancellation: 'Anulación',
	holidayReturn: 'Devolución por feriado',
	initialLoad: 'Carga inicial',
	yearClose: 'Cierre de año',
	correction: 'Corrección',
}

/**
 * A quantity with its sign: +15, −0,5.
 *
 * @param quantity
 */
export const signed = (quantity) => (quantity > 0 ? `+${number(quantity)}` : quantity < 0 ? `−${number(-quantity)}` : '0')

/**
 * A Recount's line as HR previews it: 2025: +5 días feriado legal; a Closed year's says where it is written.
 *
 * @param {object} line the API's Recount line: its {year, leaveTypeTitle, measure, days, closed}
 */
export function recountText(line) {
	const size = Math.abs(line.days)
	const word = line.measure === 'hours' ? (size === 1 ? 'hora' : 'horas') : (size === 1 ? 'día' : 'días')
	const text = `${line.year}: ${signed(line.days)} ${word} ${line.leaveTypeTitle.toLowerCase()}`
	return line.closed ? `${text} (año cerrado: se escribe en el año en curso como «Corrección de ${line.year}»)` : text
}

/**
 * Who wrote a Movement: its account, or the app on its own.
 *
 * @param movement
 */
export const author = (movement) => movement.actor?.name ?? 'Automático (la app)'

/**
 * 179 → 14 años y 11 meses.
 *
 * @param months
 */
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
