<!-- aps-agent-rules: start 683480799c1ec8bc422e3ac1b5788e418bba62ff; generated, edit in APS-Conecta/.github -->
<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# AGENTS.md: APS-Conecta/recursos-humanos

These shared rules are written once in APS-Conecta/.github. The rules of this repo alone sit under "This repo", below the block.

- Language: code, identifiers, comments, tests, commits, PRs and issues are English. Text a person reads is Spanish (es-CL) in «tú». Domain terms keep the spelling `CONTEXT.md` gives them.
- Names: a shipped table, column, route, operation id or API field is never renamed; anything else is renamed only in code the change already touches.
- Change: the smallest change that fixes the root cause. DRY, KISS, YAGNI, SOLID.
- Gate: before a PR, run what CI runs (the "This repo" section lists the commands). A step not run is named in the PR, never reported as passed. Never weaken a gate; fix the input.
- Never hand-edit lockfiles, generated files, or dependency lists outside a ticket that names the dependency.
- One ticket per PR, holding every change its description claims; under 50 lines of hand-written source (generated output and upstream syncs excluded).
- Commits and PR titles: English Conventional Commits; trailer `Assisted-by: <agent>:<model>`; author = the identity of `main`'s commits; no `Signed-off-by`; never force-push `main`.
- New files carry SPDX headers (`2026 APS Conecta`, `AGPL-3.0-or-later`).
- Secrets never appear on a command line or in a log.
- Security work starts with the repo's threat model when it has one.
- Cross-repo citations: `APS-Conecta/<repo>#N` and `<repo>#ADR-NNNN`.
- Agent skills: issues on GitHub (`APS-Conecta/recursos-humanos`) through `gh`, see `docs/agents/issue-tracker.md`; canonical triage labels, see `docs/agents/triage-labels.md`; `CONTEXT.md` plus `docs/adr/`, see `docs/agents/domain.md`.
- `docs/agents/` and `.github/workflows/aps-agent-rules.yml` are rendered with this block from APS-Conecta/.github: edit them there.
<!-- aps-agent-rules: end -->

## This repo

# AGENTS.md — «Recursos Humanos»

Nextcloud 34 app for APS Conecta Gestión: the establishment's official record of its staff's leave (release 1), then
of ratings (release 2) and career scores (release 3), under Ley 19.378. The spec is APS-Conecta/recursos-humanos#1;
its tickets live in this repo.

## Working rules

- **A ticket's stories:** before implementing, read the stories the «Story → ticket map» comment on
  recursos-humanos#1 (`gh issue view 1 --comments`) lists for the ticket and for «Every ticket»; the ticket repeats none.
- **Names:** code is English, using the English terms `CONTEXT.md` gives (Request, Balance, Available, Movement,
  AnnualLeave, AdministrativeDay; Jefatura is kept). Never rename a table, column, route, controller action (an
  OpenAPI operation id) or API field once it ships: API v1 only grows, and a breaking change ships as v2 beside it.
- **The ledger is the record** (ADR 0001): a Balance is the sum of Movements, never stored or typed over; a Closed
  year receives no Movements. **Rules are data** (ADR 0002): the law's numbers live in dated Rule versions that
  arrive with app updates, never in code.
- **Deploy:** the suite must run a `background-job:worker` for
  `OCA\RecursosHumanos\BackgroundJob\RecordSheetRewrite` at least once a minute, as the `WORKER` in the `Makefile`
  does, so the Record sheet shows a change within a minute (recursos-humanos#1). It must enable Nextcloud's
  admin_audit app and let its info lines through, as `instance-up` in the `Makefile` does, so each line `Audit::log`
  writes reaches the audit log.
- **Privacy:** a Sick leave is dates only, and everyone but the person and HR sees «Ausente»; «IA» never reads this
  app's data (ADR 0004). No personal data in logs.
- **Tests at the one seam** (recursos-humanos#1, Testing Decisions): `tests/seam/` reaches the app only through its
  OCS API, occ and the DAV a person's Files or Calendar reads, against the throwaway instance, never its classes.
  `tests/unit/` holds the static gates, nothing else. A seam test's dates hold on any day of the year it runs: build
  them from the current year, never from a day that "today" may already have passed. CI runs the two testsuites of
  `phpunit.seam.xml` at once, each on its own instance (the `seam` job in `ci.yml`): a seam test must pass in its part
  alone, and `YearCloseTest` must stay last in its part.
- **Gate before opening a PR**, what `ci.yml` and `release.yml` run: `make aps-drift` (aps-common cloned beside this
  repo); `npm ci`; `npm run lint-js`; `make bundles`; `make test`; `make deps && make instance-up && make
  test-seam`; `make openapi` with no drift in `openapi.json`; then `make instance-clean`. A step you could not run is
  named in the PR, never reported as passed.
- **`src/` changed → `npm run build`**: `js/` is build output, ignored. Never commit `js/`, `*.js.map` or
  `node_modules/`.
- **Never edit by hand** `package-lock.json`, `composer.lock`, the dependency lists in `package.json` and
  `composer.json` outside a ticket that names the dependency, `openapi.json` (generated from `ApiController` by
  `make openapi`; CI fails on drift, MetadataTest on its version and description), aps-common's copies `vendor/aps/common/src/`, `src/aps/`
  and `tests/stubs/OC/Hooks/Emitter.php` (`make aps-sync`; `make aps-drift` fails on drift), or `tests/unit/info.xsd`
  (re-copy from apps.nextcloud.com).
- **Strings:** what a person reads (templates, pages, messages) is Spanish, written as literals, in tú as the mockup
  writes it; this app uses no `t()` / `$l->t()`, like its siblings. Code, comments, commits and PR text are English.
- **Theme only:** `src/` reads Nextcloud's CSS variables and never writes a colour or a font; the suite's theme gives
  the APS palette, Fraunces and Nunito Sans (the org's shared style check, the job `style` in `ci.yml`, enforces it).
- **Code style:** one per language, each language's standard tool as shipped (rule 13 of «Estándares de código»):
  `make style` checks it and `make test` runs it first; `make format` writes what the tools fix (the `Makefile`).
- **One ticket per PR**, and it contains every change its description claims.

## Agent skills

### Issue tracker

GitHub Issues on `APS-Conecta/recursos-humanos`, via the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Canonical vocabulary, unmodified: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. All
five exist on the repo. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: [`CONTEXT.md`](CONTEXT.md) for the vocabulary, [`docs/adr/`](docs/adr/) for the decisions,
[`docs/research/aps-hr-law.md`](docs/research/aps-hr-law.md) for the legal facts and their sources. See
`docs/agents/domain.md`.
