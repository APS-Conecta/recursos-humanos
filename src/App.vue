<template>
	<NcContent appName="recursos_humanos">
		<!-- Menu by task (recursos-humanos#1): everyone starts on «Mis días», and each role's pages
			sit under its caption (PAGES). -->
		<NcAppNavigation aria-label="Recursos Humanos">
			<NcAppNavigationNew text="Nueva solicitud" @click="requesting = true">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
			</NcAppNavigationNew>
			<template #list>
				<template v-for="section in sections" :key="section.caption">
					<NcAppNavigationCaption v-if="section.caption" :name="section.caption" />
					<NcAppNavigationItem
						v-for="entry in section.pages"
						:key="entry.id"
						:name="entry.name"
						:active="view === entry.id"
						@click="show(entry.id)">
						<template #icon>
							<NcIconSvgWrapper :path="entry.icon" />
						</template>
						<template v-if="counters[entry.id] > 0" #counter>
							<NcCounterBubble :count="counters[entry.id]" type="highlighted" />
						</template>
					</NcAppNavigationItem>
				</template>
			</template>
		</NcAppNavigation>

		<NcAppContent :pageHeading="page.name">
			<!-- HR's banner while a Recount offer is open (#47), until it is settled. -->
			<NcNoteCard v-if="recountOffered" type="warning" class="rh-page">
				Llegó normativa con fecha pasada: revisa el recálculo que ofrece en «Ajustes › Normativa».
				<NcButton v-if="view !== 'settings'" variant="secondary" @click="show('settings')">
					Revisar
				</NcButton>
			</NcNoteCard>
			<component
				:is="page.component"
				v-bind="pageProps"
				@open="opened = $event"
				@loaded="people = $event"
				@decided="countToDecide"
				@registered="countToRegister"
				@settled="checkRecountOffer" />
		</NcAppContent>
		<PersonSidebar
			v-if="page.sidebar === 'person' && opened"
			:key="opened.uid"
			:entry="opened"
			:people="people"
			:writes="page.id === 'staff' && roles.hrOfficer"
			@close="opened = null"
			@saved="version++" />
		<RequestSidebar
			v-if="page.sidebar === 'request' && opened"
			:key="opened.id"
			:request="opened"
			:viewer="uid"
			@close="opened = null"
			@changed="changed" />
		<RequestDialog
			v-if="requesting"
			:decider="person?.decider ?? null"
			:honorarios="person?.regime === 'honorarios'"
			:balances="person?.days?.balances ?? []"
			@close="requesting = false"
			@sent="sent" />
	</NcContent>
</template>

<script>
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import DecisionsPage from './DecisionsPage.vue'
import MyDaysPage from './MyDaysPage.vue'
import MyRequestsPage from './MyRequestsPage.vue'
import PersonSidebar from './PersonSidebar.vue'
import RegistrationsPage from './RegistrationsPage.vue'
import RequestDialog from './RequestDialog.vue'
import RequestSidebar from './RequestSidebar.vue'
import SettingsPage from './SettingsPage.vue'
import StaffPage from './StaffPage.vue'
import TeamPage from './TeamPage.vue'
import { ocsGet } from './api.js'
import { mdiAccountCheckOutline, mdiAccountGroupOutline, mdiAccountMultipleOutline, mdiCalendarAccountOutline, mdiClipboardCheckOutline, mdiCogOutline, mdiFormatListBulleted, mdiPlus } from './icons.js'

/**
 * Every page, in the menu's order: its name (also its heading), its icon, the role that sees it
 * (sees), the caption it sits under, its component and, when its rows open a sidebar, which one.
 */
const PAGES = [
	{ id: 'my-days', name: 'Mis días', icon: mdiCalendarAccountOutline, role: 'everyone', caption: '', component: MyDaysPage },
	{ id: 'my-requests', name: 'Mis solicitudes', icon: mdiFormatListBulleted, role: 'everyone', caption: '', component: MyRequestsPage, sidebar: 'request' },
	{ id: 'decisions', name: 'Por decidir', icon: mdiAccountCheckOutline, role: 'decider', caption: 'Jefatura', component: DecisionsPage },
	{ id: 'team', name: 'Mi equipo', icon: mdiAccountMultipleOutline, role: 'jefatura', caption: 'Jefatura', component: TeamPage, sidebar: 'person' },
	{ id: 'registrations', name: 'Por registrar', icon: mdiClipboardCheckOutline, role: 'hrOfficer', caption: 'Recursos Humanos', component: RegistrationsPage },
	{ id: 'staff', name: 'Personal', icon: mdiAccountGroupOutline, role: 'readsEveryone', caption: 'Recursos Humanos', component: StaffPage, sidebar: 'person' },
	{ id: 'settings', name: 'Ajustes', icon: mdiCogOutline, role: 'settings', caption: 'Recursos Humanos', component: SettingsPage },
]

/** The pages a link may open by its #fragment, as the notifications (Notifier) and the «Mis días» widget do. */
const LINKS = { 'mis-dias': 'my-days', 'mis-solicitudes': 'my-requests', 'por-decidir': 'decisions', 'mi-equipo': 'team', 'por-registrar': 'registrations', personal: 'staff', ajustes: 'settings' }

export default {
	name: 'App',
	components: { NcAppContent, NcAppNavigation, NcAppNavigationCaption, NcAppNavigationItem, NcAppNavigationNew, NcButton, NcContent, NcCounterBubble, NcIconSvgWrapper, NcNoteCard, PersonSidebar, RequestDialog, RequestSidebar },

	setup: () => ({ mdiPlus }),
	data: () => ({
		view: LINKS[window.location.hash.slice(1)] ?? 'my-days',
		uid: '',
		roles: { hrOfficer: false, director: false, subdirector: false, jefatura: false, standIn: false, overview: false, administrator: false },
		/** The viewer's own record, for who decides their Requests; null until the app makes it. */
		person: null,
		/** How many Requests wait for the viewer's decision, and how many approved ones for HR to register, by page. */
		counters: { decisions: 0, registrations: 0 },
		/** «Personal»'s entries, for the Jefatura picker. */
		people: [],
		/** The row whose sidebar is open: a person's entry, or a Request. */
		opened: null,
		version: 0,
		/** Whether «Nueva solicitud» is open. */
		requesting: false,
		/** Whether a Recount offer is open, for HR's banner. */
		recountOffered: false,
	}),

	computed: {
		/**
		 * Who sees each role's pages: everyone; a decider, who may decide someone's Requests (a
		 * Jefatura, a Stand-in, the Director or the Subdirector «(S)»); a Jefatura or an active
		 * Stand-in, who leads a team; an HR officer; whoever reads everyone, an HR officer or an
		 * Overview group member, who reads «Personal» without its HR actions; and «Ajustes»'s
		 * readers, an HR officer or a Nextcloud administrator, who picks the Overview groups there.
		 */
		sees() {
			const { hrOfficer, director, subdirector, jefatura, standIn, overview, administrator } = this.roles
			return { everyone: true, decider: jefatura || standIn || director || subdirector, jefatura: jefatura || standIn, hrOfficer, readsEveryone: hrOfficer || overview, settings: hrOfficer || administrator }
		},

		page() {
			return PAGES.find((page) => page.id === this.view) ?? PAGES[0]
		},

		/** What the open page takes: a page whose rows open a sidebar, the open row; «Ajustes», the viewer's roles. */
		pageProps() {
			if (this.page.sidebar) {
				return { selected: this.selected, version: this.version }
			}
			return this.page.id === 'settings' ? { roles: this.roles } : {}
		},

		/** The pages the viewer sees, in runs under their caption. */
		sections() {
			const sections = []
			for (const page of PAGES.filter((page) => this.sees[page.role])) {
				if (sections.at(-1)?.caption !== page.caption) {
					sections.push({ caption: page.caption, pages: [] })
				}
				sections.at(-1).pages.push(page)
			}
			return sections
		},

		/** The open row, as its page marks it: a person by uid, a Request by id. */
		selected() {
			return this.opened === null ? null : (this.page.sidebar === 'person' ? this.opened.uid : this.opened.id)
		},
	},

	async mounted() {
		try {
			const me = await ocsGet('me')
			this.uid = me.uid
			this.roles = me.roles
			this.person = me.person
		} catch {
			// Without the roles the menu keeps everyone's pages, which need none.
		}
		// The «Mis días» widget's «Pedir días»: the form opens once the record it reads is in.
		this.requesting ||= window.location.hash === '#pedir-dias'
		this.countToDecide()
		this.countToRegister()
		this.checkRecountOffer()
	},

	methods: {
		show(view) {
			this.view = view
			this.opened = null
		},

		async countToDecide() {
			if (!this.sees.decider) {
				return
			}
			try {
				this.counters.decisions = (await ocsGet('decisions')).requests.length
			} catch {
				// The counter is a hint; «Por decidir» itself says when it cannot load.
			}
		},

		async countToRegister() {
			if (!this.roles.hrOfficer) {
				return
			}
			try {
				this.counters.registrations = (await ocsGet('registrations')).requests.length
			} catch {
				// The counter is a hint; «Por registrar» itself says when it cannot load.
			}
		},

		async checkRecountOffer() {
			if (!this.roles.hrOfficer) {
				return
			}
			try {
				this.recountOffered = (await ocsGet('recount-offers')).offers.some((offer) => offer.state === 'open')
			} catch {
				// The banner is a hint; «Ajustes › Normativa» itself says when it cannot load.
			}
		},

		/**
		 * A Request its sidebar just withdrew or asked the Cancellation of: the sidebar and the list show it as it is now.
		 *
		 * @param request
		 */
		changed(request) {
			this.opened = request
			this.version++
		},

		/**
		 * A Request just sent opens in «Mis solicitudes», with its sidebar.
		 *
		 * @param request
		 */
		sent(request) {
			this.requesting = false
			this.show('my-requests')
			this.opened = request
			this.version++
		},
	},
}
</script>

<style>
/* NcAppNavigation's toggle sits in the content's top corner, open or folded: a page's title and
   its content start beside it, never under it (Estadística's heading, as «IA» uses it). */
.rh-page {
	padding-inline: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 3) 24px;
}

.rh-page h2 {
	display: flex;
	align-items: center;
	min-height: var(--default-clickable-area);
	margin: var(--app-navigation-padding) 0 0;
}

/* A page that only waits fills the content area under HR's banner, so its spinner sits in the middle, as in Nextcloud's
   Files. */
.app-content:has(> .rh-page > .loading-icon) {
	display: flex;
	flex-direction: column;
}

.rh-page:has(> .loading-icon) {
	display: flex;
	flex-direction: column;
	flex-grow: 1;
}

.rh-page > .loading-icon {
	flex-grow: 1;
	/* Out of the title's indent, to the middle of the area. */
	margin-inline-start: calc(24px - var(--default-clickable-area) - var(--default-grid-baseline) * 3);
}

/* A page's sections. */
.rh-page h3 {
	margin-block: calc(var(--default-grid-baseline) * 4) var(--default-grid-baseline);
	font-size: var(--default-font-size);
	font-weight: bold;
}

/* Every page's quieter text, its refusals, and numbers that line up in a column. */
.rh-hint {
	color: var(--color-text-maxcontrast);
}

.rh-error {
	color: var(--color-text-error);
}

.rh-number {
	font-variant-numeric: tabular-nums;
}

/* A page's table of people («Personal», «Mi equipo»): each row opens the person's sidebar. */
.rh-table-wrap {
	overflow-x: auto;
}

.rh-table {
	width: 100%;
	border-collapse: collapse;
}

.rh-table th,
.rh-table td {
	padding: calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border);
	text-align: start;
	vertical-align: top;
}

.rh-table tbody tr {
	cursor: pointer;
}

.rh-table tbody tr:hover,
.rh-table tbody tr:focus-visible,
.rh-table tbody tr.rh-selected {
	background-color: var(--color-background-hover);
}

.rh-table .rh-number {
	white-space: nowrap;
}

/* A Request in a queue («Por decidir», «Por registrar»): its head, its facts, a form and its buttons. */
.rh-card {
	max-width: 720px;
	margin-block: calc(var(--default-grid-baseline) * 3);
	padding: calc(var(--default-grid-baseline) * 3.5) calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
}

.rh-card__head,
.rh-card__chips {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-start;
	justify-content: space-between;
	gap: calc(var(--default-grid-baseline) * 2);
}

.rh-card__foot {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-top: calc(var(--default-grid-baseline) * 3);
}

.rh-card__foot .rh-hint {
	flex: 1 1 260px;
}

.rh-card .rh-form {
	margin-top: calc(var(--default-grid-baseline) * 3);
}

/* A sidebar's body, and its sections. */
.rh-sidebar {
	padding: 0 calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
}

.rh-sidebar h3 {
	margin-block: calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 2);
	font-size: var(--default-font-size);
	font-weight: bold;
}

/* A record's facts, label above value, whatever Nextcloud's own dl styles say. */
.rh-record dt,
.rh-record dd {
	display: block;
	float: none;
	width: auto;
	margin: 0;
	padding: 0;
	text-align: start;
}

.rh-record dt {
	margin-top: calc(var(--default-grid-baseline) * 3);
	color: var(--color-text-maxcontrast);
}

/* A record's or a Request's trail, oldest step first. */
.rh-trail {
	padding-inline-start: calc(var(--default-grid-baseline) * 5);
}

.rh-trail li + li {
	margin-top: calc(var(--default-grid-baseline) * 2);
}
</style>
