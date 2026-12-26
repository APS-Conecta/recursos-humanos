# Local dev and test for «Recursos Humanos»: «IA»'s harness, which is Estadística's (README, «Inicio rápido de desarrollo»).
#
#   `make test`       the static gates in a bare PHP container, no Nextcloud, after `make style`.
#   `make style`      rule 13 of «Estándares de código»: each language's standard tool, as shipped.
#   `make format`     writes what those tools fix.
#   `make instance-*` a throwaway Nextcloud 34 + PostgreSQL 18 (compose.dev.yaml), on DEV_PORT (8086 by default).
#   `make test-seam`  the one seam (recursos-humanos#1): the app's OCS API and occ against that
#                     instance, as a person or an operator sees it.
#   `make aps-sync`   copy aps-common (a sibling checkout at ../aps-common) into its committed homes.

IMG := recursos-humanos-test
APS ?= $(CURDIR)/../aps-common
# As the person who runs make, so what it writes in the checkout is theirs; that account has no home in the image.
DOCKER := docker run --rm --user "$(shell id -u):$(shell id -g)" -e HOME=/tmp -v "$(CURDIR)":/app -v "$(APS)":/aps-common -w /app $(IMG)
# The instance's compose project and host port. A second instance runs beside the first when
# both are set: make instance-up DEV_PROJECT=recursos-humanos-dev-b DEV_PORT=8095
DEV_PROJECT ?= recursos-humanos-dev
DEV_PORT ?= 8086
# compose.dev.yaml reads DEV_PORT, scripts/openapi.sh reads DEV_PROJECT.
export DEV_PROJECT DEV_PORT
COMPOSE := docker compose -f compose.dev.yaml -p $(DEV_PROJECT)
OCC := $(COMPOSE) exec --user www-data nextcloud php occ
# A background-job worker for the Record sheet's rewrite, restarted when its 30 s end so it reads
# the app's code afresh («IA»'s WORKER).
WORKER := while :; do php occ background-job:worker -t 30 'OCA\\RecursosHumanos\\BackgroundJob\\RecordSheetRewrite'; done

.PHONY: test style format bundles build-test-image deps instance-up instance-occ instance-down instance-clean test-seam openapi aps-sync aps-drift clean

build-test-image:
	docker build -q -f Dockerfile.test -t $(IMG) . >/dev/null

# Vendor lands through the container, so no host PHP is needed. composer.json's path repository
# reads aps-common from the sibling mounted at /aps-common.
deps: build-test-image
	$(DOCKER) composer install --no-interaction --no-progress

test: style
	$(DOCKER) vendor/bin/phpunit --configuration phpunit.xml --testdox

# One code style per language (rule 13): JS and Vue with Nextcloud's ESLint config (eslint.config.mjs, on the host:
# npm ci first), PHP with Nextcloud's coding standard through php-cs-fixer (.php-cs-fixer.dist.php) and shell with
# shellcheck, the last two in the test image. Every check runs before the target fails, so one run names every line to
# change.
STYLE := status=0; \
	vendor/bin/php-cs-fixer check --diff || status=1; \
	shellcheck scripts/*.sh || status=1; \
	exit $$status

style: deps
	npm run lint-js; status=$$?; \
	$(DOCKER) sh -c '$(STYLE)' || status=1; \
	exit $$status

# shellcheck fixes nothing: what it finds is changed by hand.
format: deps
	-npm run lint-js -- --fix
	$(DOCKER) vendor/bin/php-cs-fixer fix

# js/ is built, not committed: the release builds it before packing. This asserts the bundle
# and its licence file exist, the failure pack-app itself cannot see.
BUNDLES := main.js main.js.LICENSE.txt

bundles:
	npm run build
	@for f in $(BUNDLES:%=js/recursos_humanos-%); do \
		test -s "$$f" || { echo "::error::npm run build produced no $$f"; exit 1; }; \
	done

# The cargo groups and the Jefaturas' category group the suite's Provisionador creates (gestion-aio
# teams.py), so roles read here as they do on the suite. The enable runs the app's migrations as a
# clinic's occ app:enable does.
GROUPS := role-recursos-humanos role-director-cesfam role-subdirector-jefe-tecnico cat-jefaturas

instance-up:
	$(COMPOSE) up -d --wait
	for g in $(GROUPS); do $(OCC) group:add $$g >/dev/null 2>&1 || true; done
	# Its welcome modal covers every page a browser check opens.
	$(OCC) app:disable firstrunwizard >/dev/null
	# Team folders, as on the suite: the Record sheet's restricted folder is one. Docker creates
	# custom_apps/ root-owned for this repo's bind mount, and the App Store installs there.
	$(COMPOSE) exec nextcloud chown www-data:www-data /var/www/html/custom_apps
	$(OCC) app:enable groupfolders 2>/dev/null || $(OCC) app:install groupfolders
	$(OCC) app:enable recursos_humanos
	# Nextcloud's audit log, which the app writes one line to per audited action. admin_audit
	# writes at info, below the default warn level: let its lines through, and only its
	# lines, via log.condition.
	$(OCC) app:enable admin_audit
	$(OCC) config:system:set log.condition apps 0 --value=admin_audit
	# Restart AFTER enabling: the web workers cache the route collection and the enabled apps
	# in APCu, and occ cannot invalidate it (Estadística's Makefile, farmacia d4b7e43).
	$(COMPOSE) restart nextcloud
	$(COMPOSE) up -d --wait
	$(COMPOSE) exec -d --user www-data nextcloud sh -c "$(WORKER)"
	@echo "Instance ready at http://localhost:$(DEV_PORT) (admin / admin)"

# Run any occ command:  make instance-occ CMD="app:list"
instance-occ:
	$(OCC) $(CMD)

instance-down:
	$(COMPOSE) down

# Wipe the instance including its database.
instance-clean:
	$(COMPOSE) down -v

# One part of the seam suite (phpunit.seam.xml's testsuites), as CI runs each on its own instance:
# make test-seam PART=part-1. Without PART, the whole suite.
PART ?=

# RecountOfferTest acts out an app update by writing the Rule versions' seed (recursos-humanos#47),
# which the bind mount leaves to the checkout's owner.
test-seam:
	$(COMPOSE) exec nextcloud chmod o+w custom_apps/recursos_humanos/seeds/rule-versions.json
	$(COMPOSE) exec --user www-data -w /var/www/html/custom_apps/recursos_humanos nextcloud \
		php vendor/bin/phpunit --configuration phpunit.seam.xml $(if $(PART),--testsuite $(PART)) --testdox

# Regenerate openapi.json from ApiController's attributes and docblocks.
openapi:
	scripts/openapi.sh

# Copy the aps-common package into its committed homes: vendor/aps/common/src (PHP), the stub its
# trait needs under tests/stubs/, and the JS half under src/aps/ (aps-common ADR 0001). The old
# copies go first, so a file the package dropped is dropped here too.
aps-sync:
	@test -d "$(APS)/src" || { echo "aps-common not found at $(APS): clone the sibling first"; exit 1; }
	rm -rf vendor/aps/common/src src/aps
	mkdir -p vendor/aps/common tests/stubs/OC/Hooks src/aps
	git -C "$(APS)" archive HEAD src | tar -x -C vendor/aps/common
	cp "$(APS)/stub/OC/Hooks/Emitter.php" tests/stubs/OC/Hooks/Emitter.php
	git -C "$(APS)" archive HEAD js | tar -x -C src/aps --strip-components=1
	rm -f src/aps/*.test.js

# The committed copies must equal the package. `git status --porcelain` (not diff --exit-code), so
# a rename that deletes one file and adds another is seen.
aps-drift: aps-sync
	@drift="$$(git status --porcelain -- vendor/aps/common/src src/aps tests/stubs/OC/Hooks/Emitter.php)"; \
	if [ -n "$$drift" ]; then \
		printf '%s\n' "$$drift"; \
		echo "::error::aps-common artifacts are behind the package. Run 'make aps-sync' and commit the result."; \
		exit 1; \
	fi

clean:
	docker rmi $(IMG) 2>/dev/null || true
