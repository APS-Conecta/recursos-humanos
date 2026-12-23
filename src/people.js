// How the screens write a person record's values (CONTEXT.md, the mockup).

/** The Regimes by their API value. */
export const REGIMES = {
	estatutoAps: 'Estatuto APS',
	honorarios: 'Honorarios / sin derecho',
}

/**
 * A person's cargos on one line.
 *
 * @param cargos
 */
export const cargoLine = (cargos) => cargos.join(' · ')

/**
 * A Unix time as the trail shows it.
 *
 * @param seconds
 */
export const stamp = (seconds) => new Date(seconds * 1000).toLocaleString('es-CL', { dateStyle: 'medium', timeStyle: 'short' })
