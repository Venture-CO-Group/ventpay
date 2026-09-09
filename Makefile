.PHONY: help init install up down check test lint stan fresh openapi human secrets

help:
	@echo "init    - első indítás tiszta gépen"
	@echo "up      - konténerek indítása"
	@echo "down    - konténerek leállítása"
	@echo "check   - lint + stan + test (a commit-kapu ezt futtatja)"
	@echo "test    - Pest tesztek"
	@echo "fresh   - migrate:fresh --seed"
	@echo "install - fejlesztői titkok generálása (.env)"
	@echo "secrets - titok- és kártyaadat-szkenner"
	@echo "human   - a nyitott emberi kapuk listája"

init:
	composer install
	php artisan ventpay:install
	docker compose up -d --wait
	php artisan migrate --seed
	npm install

install:
	php artisan ventpay:install

up:
	docker compose up -d --wait

down:
	docker compose down

check: lint stan secrets test

lint:
	./vendor/bin/pint --test

stan:
	./vendor/bin/phpstan analyse --memory-limit=1G

test:
	./vendor/bin/pest --parallel

secrets:
	./scripts/secret-scan.sh

fresh:
	php artisan migrate:fresh --seed

openapi:
	npx @redocly/cli lint docs/openapi/ventpay-v1.yaml

human:
	@grep -n "⬜" HUMAN-QUEUE.md || echo "Nincs nyitott emberi kapu."
