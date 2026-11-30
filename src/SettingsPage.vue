<template>
	<div class="rh-page">
		<h2>Ajustes</h2>
		<OverviewGroupsSection v-if="roles.administrator" />
		<section v-if="roles.hrOfficer">
			<h3>Normativa</h3>
			<p class="rh-hint">
				Las reglas con que la app cuenta los días, con su versión, desde cuándo rigen y su base. Las de la ley llegan solo con las actualizaciones de la aplicación; las de cada permiso local, con los cambios de «Permisos locales».
			</p>
			<NcLoadingIcon v-if="state === 'loading'" />
			<NcNoteCard v-else-if="state === 'failed'" type="error">
				No se pudo cargar la normativa. Recarga la página.
			</NcNoteCard>
			<ul v-else class="rh-rules">
				<li v-for="rule in rules" :key="`${rule.rule}/${rule.version}`" class="rh-rule">
					<NcIconSvgWrapper :path="mdiScaleBalance" />
					<div>
						<div class="rh-rule__title">
							<strong>{{ rule.title }}</strong>
							<span class="rh-hint">versión {{ rule.version }}</span>
							<NcChip v-if="rule.establishmentRule" text="Regla del establecimiento" no-close />
						</div>
						<div>{{ rule.summary }}</div>
						<div class="rh-hint">
							{{ rule.basis }} · vigente desde el {{ longDay(rule.from) }}
						</div>
					</div>
				</li>
			</ul>
		</section>
		<section v-if="roles.hrOfficer">
			<h3>Permisos locales</h3>
			<p class="rh-hint">
				Los permisos propios del establecimiento. Al agregar uno, el personal del Estatuto APS recibe de inmediato sus días u horas del año. Cambiar los días por año crea una versión con su fecha de vigencia: lo ya concedido y contado no cambia.
			</p>
			<NcLoadingIcon v-if="localState === 'loading'" />
			<NcNoteCard v-else-if="localState === 'failed'" type="error">
				No se pudieron cargar los permisos locales. Recarga la página.
			</NcNoteCard>
			<template v-else>
				<ul class="rh-rules">
					<li v-for="type in localTypes" :key="type.id" class="rh-rule">
						<NcIconSvgWrapper :path="mdiCalendarAccountOutline" />
						<div>
							<div class="rh-rule__title">
								<strong>{{ type.name }}</strong>
								<NcChip v-if="!type.needsApproval" text="Sin aprobación" no-close />
							</div>
							<div>{{ localTerms(type) }}</div>
							<div class="rh-hint">
								{{ versionsText(type) }}
							</div>
							<form v-if="changing === type.id" class="rh-delegation" @submit.prevent="change(type)">
								<NcTextField v-model="perYear"
									:label="type.measure === 'hours' ? 'Horas por año' : 'Días por año'"
									type="number"
									min="0.5"
									step="0.5" />
								<NcDateTimePickerNative id="rh-local-from"
									label="Vigente desde"
									type="date"
									:model-value="asDate(from)"
									@update:model-value="from = asDay($event)" />
								<p v-if="changeError" class="rh-error">
									{{ changeError }}
								</p>
								<div class="rh-actions">
									<NcButton variant="tertiary" @click="changing = null">
										Cancelar
									</NcButton>
									<NcButton variant="primary" type="submit" :disabled="saving">
										Guardar versión
									</NcButton>
								</div>
							</form>
							<NcButton v-else variant="tertiary" @click="startChange(type)">
								Cambiar días por año
							</NcButton>
						</div>
					</li>
				</ul>
				<form class="rh-delegation" @submit.prevent="add">
					<NcTextField v-model="draft.name" label="Nombre" />
					<NcSelect v-model="draft.measure"
						input-label="Se cuenta en"
						:options="[{ id: 'days', label: 'Días' }, { id: 'hours', label: 'Horas' }]"
						:reduce="(option) => option.id"
						:clearable="false" />
					<NcSelect v-model="draft.unit"
						input-label="Días que toma"
						:options="[{ id: 'habiles', label: 'Días hábiles' }, { id: 'corridos', label: 'Días corridos' }]"
						:reduce="(option) => option.id"
						:clearable="false" />
					<NcTextField v-model="draft.perYear"
						:label="draft.measure === 'hours' ? 'Horas por año' : 'Días por año'"
						type="number"
						min="0.5"
						step="0.5" />
					<NcCheckboxRadioSwitch v-model="draft.halfDays" type="switch" :disabled="draft.measure === 'hours'">
						Se puede tomar por medios días
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-model="draft.lapses" type="switch">
						Lo no usado caduca al cierre del año
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-model="draft.needsApproval" type="switch">
						Requiere aprobación de la jefatura
					</NcCheckboxRadioSwitch>
					<p v-if="addError" class="rh-error">
						{{ addError }}
					</p>
					<div>
						<NcButton variant="primary" type="submit" :disabled="saving">
							Agregar permiso local
						</NcButton>
					</div>
				</form>
			</template>
		</section>
		<section v-if="roles.hrOfficer">
			<h3>Delegación</h3>
			<p class="rh-hint">
				El acto del Director/a que permite a las jefaturas directas decidir las solicitudes en su nombre. Aparece en cada aprobación y en el comprobante.
			</p>
			<NcLoadingIcon v-if="delegationState === 'loading'" />
			<NcNoteCard v-else-if="delegationState === 'failed'" type="error">
				No se pudo cargar la delegación. Recarga la página.
			</NcNoteCard>
			<template v-else>
				<dl class="rh-record">
					<dt>Vigente</dt>
					<dd v-if="delegation">
						{{ delegationText(delegation) }}
						<span class="rh-hint">· registrada por {{ delegation.recordedBy.name }} el {{ stamp(delegation.recordedAt) }}</span>
					</dd>
					<dd v-else>
						Sin registrar: hasta que la registres, las jefaturas no pueden decidir.
					</dd>
					<dt>Delega en</dt>
					<dd>La jefatura directa que Recursos Humanos asigna a cada persona. Sin jefatura, decide el Director/a.</dd>
				</dl>
				<form class="rh-delegation" @submit.prevent="record">
					<NcTextField v-model="number" label="N° de resolución" />
					<NcDateTimePickerNative id="rh-delegation-date"
						label="Fecha"
						type="date"
						:model-value="asDate(date)"
						@update:model-value="date = asDay($event)" />
					<p v-if="error" class="rh-error">
						{{ error }}
					</p>
					<div>
						<NcButton variant="primary" type="submit" :disabled="saving">
							Guardar delegación
						</NcButton>
					</div>
				</form>
			</template>
		</section>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsGet, ocsPost, refusal } from './api.js'
import { asDate, asDay, longDay, number, quantityWord } from './days.js'
import { mdiCalendarAccountOutline, mdiScaleBalance } from './icons.js'
import OverviewGroupsSection from './OverviewGroupsSection.vue'
import { stamp } from './people.js'
import { delegationText } from './requests.js'

/** A new Local leave type's fields before HR types them. */
const NEW_TYPE = { name: '', measure: 'days', unit: 'habiles', perYear: '', halfDays: false, lapses: false, needsApproval: true }

/**
 * «Ajustes» (recursos-humanos#5, #6, #11, #15): for HR, «Normativa», the Rule versions the app
 * applies, read-only; «Permisos locales», where HR adds the establishment's own Leave types and
 * changes their days or hours per year by a dated version; and «Delegación», the Director's act HR
 * records so that the Jefaturas can decide. For a Nextcloud administrator, «Grupos con vista
 * general». The other sections arrive with their tickets.
 */
export default {
	name: 'SettingsPage',
	components: { NcButton, NcCheckboxRadioSwitch, NcChip, NcDateTimePickerNative, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcSelect, NcTextField, OverviewGroupsSection },
	props: {
		/** The viewer's roles (GET me): an HR officer sees HR's sections, an administrator «Grupos con vista general». */
		roles: { type: Object, required: true },
	},
	setup: () => ({ asDate, asDay, delegationText, longDay, mdiCalendarAccountOutline, mdiScaleBalance, stamp }),
	data: () => ({
		state: 'loading',
		rules: [],
		delegationState: 'loading',
		/** The Delegation in force, null until HR records one. */
		delegation: null,
		/** The form's resolution number and date. */
		number: '',
		date: '',
		error: '',
		saving: false,
		localState: 'loading',
		localTypes: [],
		/** The new Local leave type's form. */
		draft: { ...NEW_TYPE },
		addError: '',
		/** The id of the Local leave type whose days per year are being changed; null for none. */
		changing: null,
		/** The new version's days or hours per year and «vigente desde». */
		perYear: '',
		from: '',
		changeError: '',
	}),
	mounted() {
		if (this.roles.hrOfficer) {
			this.loadRules()
			this.loadLocalTypes()
			this.loadDelegation()
		}
	},
	methods: {
		async loadRules() {
			try {
				this.rules = (await ocsGet('rules')).rules
				this.state = 'ready'
			} catch {
				this.state = 'failed'
			}
		},
		async loadLocalTypes() {
			try {
				this.localTypes = (await ocsGet('local-leave-types')).localLeaveTypes
				this.localState = 'ready'
			} catch {
				this.localState = 'failed'
			}
		},
		/** A Local leave type's terms in a line: «2 días hábiles por año · con medios días · caduca al cierre del año». */
		localTerms(type) {
			return [`${number(type.perYear)} ${quantityWord(type.perYear, type.unit, type.measure)} por año`,
				type.measure === 'hours' && (type.unit === 'habiles' ? 'en días hábiles' : 'en días corridos'),
				type.halfDays && 'con medios días',
				type.lapses && 'caduca al cierre del año'].filter(Boolean).join(' · ')
		},
		/** Its versions in a line: «versión 1: 2 desde el 29 nov 2026 · versión 2: 4 desde el 1 ene 2027». */
		versionsText(type) {
			return type.versions.map((version) => `versión ${version.version}: ${number(version.perYear)} desde el ${longDay(version.from)}`).join(' · ')
		},
		async add() {
			this.saving = true
			this.addError = ''
			try {
				const { localLeaveType } = await ocsPost('local-leave-types', { ...this.draft, perYear: Number(this.draft.perYear) })
				this.localTypes.push(localLeaveType)
				this.draft = { ...NEW_TYPE }
				this.loadRules()
			} catch (error) {
				this.addError = refusal(error) ?? 'No se pudo agregar el permiso. Inténtalo de nuevo.'
			} finally {
				this.saving = false
			}
		},
		startChange(type) {
			this.changing = type.id
			this.perYear = String(type.perYear)
			this.from = ''
			this.changeError = ''
		},
		async change(type) {
			this.saving = true
			this.changeError = ''
			try {
				const { localLeaveType } = await ocsPost(`local-leave-types/${type.id}/versions`, { perYear: Number(this.perYear), from: this.from })
				this.localTypes = this.localTypes.map((known) => (known.id === type.id ? localLeaveType : known))
				this.changing = null
				this.loadRules()
			} catch (error) {
				this.changeError = refusal(error) ?? 'No se pudo guardar la versión. Inténtalo de nuevo.'
			} finally {
				this.saving = false
			}
		},
		async loadDelegation() {
			try {
				this.delegation = (await ocsGet('settings/delegation')).delegation
				this.delegationState = 'ready'
			} catch {
				this.delegationState = 'failed'
			}
		},
		async record() {
			this.saving = true
			this.error = ''
			try {
				this.delegation = (await ocsPost('settings/delegation', { number: this.number, date: this.date })).delegation
				this.number = ''
				this.date = ''
			} catch (error) {
				this.error = refusal(error) ?? 'No se pudo guardar la delegación. Inténtalo de nuevo.'
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.rh-rules {
	max-width: 820px;
	margin: calc(var(--default-grid-baseline) * 3) 0;
	padding: 0;
	list-style: none;
}

.rh-rule {
	display: flex;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 3);
	padding-block: calc(var(--default-grid-baseline) * 3);
	border-bottom: 1px solid var(--color-border);
}

.rh-rule__title {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.rh-actions {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
}

.rh-delegation {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	max-width: 420px;
	margin-block: calc(var(--default-grid-baseline) * 3);
}
</style>
