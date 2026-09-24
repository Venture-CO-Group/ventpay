.PHONY: help init install up down reset check test lint stan fresh openapi human secrets review

help:
	@echo "init    - első indítás tiszta gépen"
	@echo "up      - konténerek indítása"
	@echo "down    - konténerek leállítása"
	@echo "reset   - konténerek + adatkötetek törlése, majd init (dev adat elveszik)"
	@echo "check   - lint + stan + test (a commit-kapu ezt futtatja)"
	@echo "test    - Pest tesztek"
	@echo "fresh   - migrate:fresh --seed"
	@echo "install - fejlesztői titkok generálása (.env)"
	@echo "secrets - titok- és kártyaadat-szkenner"
	@echo "review  - coderabbit review a helyi változásokra"
	@echo "human   - a nyitott emberi kapuk listája"

init:
	composer install
	php artisan ventpay:install
	docker compose up -d --wait
	php artisan ventpay:provision-db
	php artisan migrate --seed --database=pgsql_owner
	npm install

install:
	php artisan ventpay:install

up:
	docker compose up -d --wait

down:
	docker compose down

# The Postgres password only takes effect when the volume is initialised, so a
# regenerated DB_PASSWORD needs the volume rebuilt. This drops dev data.
reset:
	docker compose down -v
	$(MAKE) init

check: lint stan secrets types test

# The frontend's type check, which the rules make part of "done" and which
# nothing ran: not this target, not CI. CI cannot yet — the private design
# packages need NPM_TOKEN (an owner step). Here it runs whenever the packages
# are installed, and says so loudly when they are not, rather than passing
# by skipping. The money rail's state tables are Record<State, …>, so this is
# what refuses a state without a position.
types:
	@if [ -d node_modules/@venture-co-group ]; then npm run --silent typecheck; \
	else echo "types: SKIPPED — @venture-co-group packages not installed (NPM_TOKEN). Not checked."; fi

lint:
	./vendor/bin/pint --test

stan:
	./vendor/bin/phpstan analyse --memory-limit=1G

# Not --parallel: Laravel creates one database per process, which needs
# CREATEDB, and the application role deliberately has neither that nor
# BYPASSRLS. A privilege is not worth a second of test time.
#
# The memory limit is explicit because the default 128M CLI limit is not a
# property of the suite: PHPUnit serialises the whole result cache in one
# json_encode() at the end of the run, and that allocation grows with the
# number of tests. The run would die after the last green test, which reads
# as a failure but is not one.
test:
	php -d memory_limit=1G ./vendor/bin/pest --exclude-group=nightly

secrets:
	./scripts/secret-scan.sh

# CodeRabbit review of the working changes. Needs `coderabbit auth login` once,
# interactively — a browser sign-in, so it is not part of `make check`.
review:
	coderabbit review --plain

fresh:
	php artisan migrate:fresh --seed --database=pgsql_owner

openapi:
	npx @redocly/cli lint docs/openapi/ventpay-v1.yaml

human:
	@grep -n "⬜" HUMAN-QUEUE.md || echo "Nincs nyitott emberi kapu."

nightly: ## a nightly mérések (tízezer előfizetés < 10 perc)
	php -d memory_limit=1G ./vendor/bin/pest --group=nightly
