// How the screens write a Request, its trail and its decider (CONTEXT.md, the mockup).

import { longDay } from './days.js'

/** Each state's chip: its words and NcChip variant. */
export const STATES = {
	pending: { name: 'Pendiente', variant: 'warning' },
	approved: { name: 'Aprobada', variant: 'primary' },
	rejected: { name: 'Rechazada', variant: 'error' },
	registered: { name: 'Registrada', variant: 'success' },
	withdrawn: { name: 'Desistida', variant: 'tertiary' },
	cancelled: { name: 'Anulada', variant: 'tertiary' },
	informed: { name: 'Informada', variant: 'warning' },
	acknowledged: { name: 'En conocimiento', variant: 'success' },
}

/** The chip of a Request whose first day had passed when it was asked (story 14). */
export const LATE = { name: 'Ingresada después', variant: 'tertiary' }

/** Who died, for a bereavement, by the API's relationship. */
export const RELATIONSHIPS = {
	child: 'Hijo o hija',
	spouse: 'Cónyuge o conviviente civil',
	childInGestation: 'Hijo o hija en gestación',
	parentOrSibling: 'Padre, madre, hermano o hermana',
}

/** Each Cancellation's chip, beside the state's: its words and NcChip variant. */
export const CANCELLATIONS = {
	asked: { name: 'Anulación pedida', variant: 'warning' },
	confirmed: { name: 'Anulación confirmada', variant: 'primary' },
	notConfirmed: { name: 'Anulación no confirmada', variant: 'error' },
}

/** «Mis solicitudes»' filter: each option's words and the states it shows; null shows them all. */
export const FILTERS = [
	{ id: 'all', name: 'Todas', states: null },
	{ id: 'inFlight', name: 'En curso', states: ['pending', 'approved', 'informed'] },
	{ id: 'registered', name: 'Registradas', states: ['registered'] },
	{ id: 'closed', name: 'Rechazadas, desistidas o anuladas', states: ['rejected', 'withdrawn', 'cancelled'] },
]

/** How a decision reads, by its capacity: «Aprobó por delegación del Director/a». */
export const CAPACITIES = {
	delegation: 'por delegación del Director/a',
	standIn: 'como subrogante',
	director: 'como Director/a',
	subdirector: 'como Director/a (S)',
	external: 'fuera de la app',
}

/**
 * In what capacity a decider decides, naming the Jefatura a Stand-in decides for: «como subrogante de Ana Rojas».
 *
 * @param capacity
 * @param standsInFor
 */
export const capacityText = (capacity, standsInFor) => (capacity === 'standIn' && standsInFor ? `como subrogante de ${standsInFor.name}` : CAPACITIES[capacity])

const STEPS = {
	asked: 'Pidió',
	approved: 'Aprobó',
	rejected: 'Rechazó',
	adjusted: 'Ajustó los días',
	registered: 'Registró',
	withdrawn: 'Desistió',
	cancellationAsked: 'Pidió la anulación',
	cancellationConfirmed: 'Confirmó la anulación',
	cancellationNotConfirmed: 'No confirmó la anulación',
	cancellationRegistered: 'Registró la anulación',
	informed: 'Informó la ausencia',
	acknowledged: 'Tomó conocimiento',
}

/**
 * A trail step's headline: «Aprobó por delegación del Director/a».
 *
 * @param step
 */
export const stepText = (step) => [STEPS[step.kind], capacityText(step.capacity, step.standsInFor)].filter(Boolean).join(' ')

/**
 * The Delegation as approvals cite it: Resolución exenta N° 1234 del 5 ene 2026.
 *
 * @param delegation
 */
export const delegationText = (delegation) => `Resolución exenta N° ${delegation.number} del ${longDay(delegation.date)}`

/** The half of the day a half-day Request takes, by its API value. */
export const HALVES = { morning: 'mañana', afternoon: 'tarde' }

/**
 * The year an Accumulation carries: the year of its last day, 31 December.
 *
 * @param request
 */
const accumulatedYear = (request) => Number(request.to.slice(0, 4))

/**
 * The range of a Request: 2 mar 2026, 2 mar 2026 – 6 mar 2026, 2 mar 2026 · mañana, or an Accumulation's «Al cierre de 2026».
 *
 * @param request
 */
export function rangeText(request) {
	if (request.kind === 'accumulation') {
		return `Al cierre de ${accumulatedYear(request)}`
	}
	const range = request.from === request.to ? longDay(request.from) : `${longDay(request.from)} – ${longDay(request.to)}`
	return request.half ? `${range} · medio día, ${HALVES[request.half]}` : range
}

/**
 * What a Request asks for, in a list: Feriado legal, or Acumulación del feriado legal 2026.
 *
 * @param request
 */
export const typeName = (request) => (request.kind === 'accumulation' ? `Acumulación del feriado legal ${accumulatedYear(request)}` : request.leaveTypeTitle)
/**
 * How the trail's first step reads its marks: who entered the Request for the person (story 36)
 * and «Ingresada después» (story 14); '' when it has neither.
 *
 * @param {object} request the API's Request
 */
export function askedMarks(request) {
	return [request.enteredBy && `Ingresada por ${request.enteredBy.name} en nombre de ${request.person.name}`, request.late && LATE.name].filter(Boolean).join(' · ')
}

/**
 * The latest trail step of a kind, such as the approval or the rejection; null when there is none.
 *
 * @param request
 * @param kind
 */
export const latestStep = (request, kind) => [...request.trail].reverse().find((step) => step.kind === kind) ?? null

/**
 * The rejected step, with the reason the person reads; null for any other state.
 *
 * @param request
 */
export const rejection = (request) => (request.state === 'rejected' ? latestStep(request, 'rejected') : null)

/**
 * The step that did not confirm the Cancellation, with its reason; null unless that is where the Cancellation is.
 *
 * @param request
 */
export const cancellationRefusal = (request) => (request.cancellation === 'notConfirmed' ? latestStep(request, 'cancellationNotConfirmed') : null)

/**
 * Whether the person may ask for the Request's Cancellation: approved or Registered, no
 * Cancellation under way, its first day still ahead, and no Sick leave, which only HR corrects
 * (the API refuses the rest).
 *
 * @param {object} request the API's Request
 * @param {string} today YYYY-MM-DD
 */
export function cancellable(request, today) {
	return request.leaveType !== 'sickLeave' && ['approved', 'registered'].includes(request.state)
		&& !['asked', 'confirmed'].includes(request.cancellation) && request.from > today
}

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
	const then = 'Después, Recursos Humanos las registra: recién ahí cambia el saldo.'
	switch (decider.capacity) {
		case 'delegation':
			return `Tu jefatura directa, ${names}, decide tus solicitudes por delegación del Director/a. ${then}`
		case 'standIn':
			return `Mientras subroga a tu jefatura, ${decider.standsInFor?.name ?? ''}, decide tus solicitudes ${names}. ${then}`
		case 'subdirector':
			return `El Director/a está ausente: decide tus solicitudes el Subdirector/a, ${names}, como Director/a (S). ${then}`
		default:
			return `Decide tus solicitudes el Director/a, ${names}. ${then}`
	}
}

/**
 * The days a Request or a preview takes off each year, by year: its count, or the days HR
 * adjusted, which lie in one year.
 *
 * @param {object} counted a Request or a preview: its {years, adjustedDays}
 */
function taken(counted) {
	return (counted.adjustedDays ?? null) === null
		? Object.fromEntries(counted.years.map((line) => [line.year, line.days]))
		: { [counted.years[0].year]: counted.adjustedDays }
}

/**
 * Available in each year of a Request in flight, or of a preview, before it and after its days
 * come off (story 28), with the year's Balance and the days asked: the per-year Saldo /
 * Disponible / Pides / Queda table. The API's Available leaves the Request itself out.
 *
 * @param {object} counted a Request or a preview: its {years, adjustedDays, available}
 */
export function afterwards(counted) {
	const days = taken(counted)
	return counted.available.map((line) => ({
		year: line.year,
		balance: line.balance,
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
