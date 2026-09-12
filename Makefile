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

check: lint stan secrets test

lint:
	./vendor/bin/pint --test

stan:
	./vendor/bin/phpstan analyse --memory-limit=1G

# Not --parallel: Laravel creates one database per process, which needs
# CREATEDB, and the application role deliberately has neither that nor
# BYPASSRLS. A privilege is not worth a second of test time.
test:
	./vendor/bin/pest --exclude-group=nightly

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
	./vendor/bin/pest --group=nightly
