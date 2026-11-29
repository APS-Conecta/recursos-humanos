// How the screens write a Request, its trail and its decider (CONTEXT.md, the mockup).

import { longDay } from './days.js'
import { LEAVE_TYPES } from './ledger.js'

/** The Leave types a person may ask for so far (recursos-humanos#6), as the type picker lists them. */
export const ASKED = ['annualLeave', 'administrativeDay']

/** Each state's chip: its words and NcChip variant. */
export const STATES = {
	pending: { name: 'Pendiente', variant: 'warning' },
	approved: { name: 'Aprobada', variant: 'primary' },
	rejected: { name: 'Rechazada', variant: 'error' },
	registered: { name: 'Registrada', variant: 'success' },
}

/** How a decision reads, by its capacity: «Aprobó por delegación del Director/a». */
export const CAPACITIES = {
	delegation: 'por delegación del Director/a',
	director: 'como Director/a',
	external: 'fuera de la app',
}

const STEPS = { asked: 'Pidió', approved: 'Aprobó', rejected: 'Rechazó', adjusted: 'Ajustó los días', registered: 'Registró' }

/** A trail step's headline: «Aprobó por delegación del Director/a». */
export const stepText = (step) => [STEPS[step.kind], CAPACITIES[step.capacity]].filter(Boolean).join(' ')

/** The Delegation as approvals cite it: Resolución exenta N° 1234 del 5 ene 2026. */
export const delegationText = (delegation) => `Resolución exenta N° ${delegation.number} del ${longDay(delegation.date)}`

/** The half of the day a half-day Request takes, by its API value. */
export const HALVES = { morning: 'mañana', afternoon: 'tarde' }

/** The year an Accumulation carries: the year of its last day, 31 December. */
const accumulatedYear = (request) => Number(request.to.slice(0, 4))

/** The range of a Request: 2 mar 2026, 2 mar 2026 – 6 mar 2026, 2 mar 2026 · mañana, or an Accumulation's «Al cierre de 2026». */
export function rangeText(request) {
	if (request.kind === 'accumulation') {
		return `Al cierre de ${accumulatedYear(request)}`
	}
	const range = request.from === request.to ? longDay(request.from) : `${longDay(request.from)} – ${longDay(request.to)}`
	return request.half ? `${range} · medio día, ${HALVES[request.half]}` : range
}

/** What a Request asks for, in a list: Feriado legal, or Acumulación del feriado legal 2026. */
export const typeName = (request) => (request.kind === 'accumulation' ? `Acumulación del feriado legal ${accumulatedYear(request)}` : LEAVE_TYPES[request.leaveType].name)

/** The rejected step, with the reason the person reads; null for any other state. */
export const rejection = (request) => (request.state === 'rejected' ? [...request.trail].reverse().find((step) => step.kind === 'rejected') ?? null : null)

/**
 * Who decides the viewer's Requests, as the form's foot and «Mis días» say it (story 15).
 *
 * @param {object} decider the API's {capacity, accounts}
 */
export function deciderText(decider) {
	const names = decider.accounts.map((account) => account.name).join(' o ')
	if (decider.capacity === 'external') {
		return 'Como Director/a, tus solicitudes se deciden fuera de la app: Recursos Humanos las registra con el número y la fecha del documento.'
	}
	if (decider.accounts.length === 0) {
		return 'Nadie puede decidir tus solicitudes: no tienes jefatura directa y el establecimiento no tiene Director/a en la app. Avísale a Recursos Humanos.'
	}
	return decider.capacity === 'delegation'
		? `Tu jefatura directa, ${names}, decide tus solicitudes por delegación del Director/a. Después, Recursos Humanos las registra: recién ahí cambia el saldo.`
		: `Decide tus solicitudes el Director/a, ${names}. Después, Recursos Humanos las registra: recién ahí cambia el saldo.`
}

/**
 * The days a Request or a preview takes off each year, by year: its count, or the days HR
 * adjusted, which lie in one year.
 *
 * @param {object} counted a Request or a preview: its {years, adjustedDays}
 */
function taken(counted) {
	return counted.adjustedDays == null
		? Object.fromEntries(counted.years.map((line) => [line.year, line.days]))
		: { [counted.years[0].year]: counted.adjustedDays }
}

/**
 * Available in each year of a Request in flight, or of a preview, before it and after its days
 * come off (story 28), with the year's Balance, its accumulated part and the days asked: the
 * per-year Saldo / Disponible / Pides / Queda table. The API's Available leaves the Request
 * itself out.
 *
 * @param {object} counted a Request or a preview: its {years, adjustedDays, available}
 */
export function afterwards(counted) {
	const days = taken(counted)
	return counted.available.map((line) => ({
		year: line.year,
		balance: line.balance,
		accumulated: line.accumulated,
		asked: days[line.year] ?? 0,
		before: line.available,
		after: line.available - (days[line.year] ?? 0),
	}))
}

/**
 * The Balance in each year of an approved Request, before and after registering it (story 49).
 *
 * @param {object} request the API's Request: its {years, adjustedDays, available}
 */
export function balanceAfter(request) {
	const days = taken(request)
	return request.available.map((line) => ({ year: line.year, before: line.balance, after: line.balance - (days[line.year] ?? 0) }))
}
