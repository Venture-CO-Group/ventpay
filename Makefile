.PHONY: help init up down check test lint stan fresh openapi human

help:
	@echo "init    - első indítás tiszta gépen"
	@echo "up      - konténerek indítása"
	@echo "down    - konténerek leállítása"
	@echo "check   - lint + stan + test (a commit-kapu ezt futtatja)"
	@echo "test    - Pest tesztek"
	@echo "fresh   - migrate:fresh --seed"
	@echo "human   - a nyitott emberi kapuk listája"

init:
	composer install
	cp -n .env.example .env || true
	docker compose up -d
	php artisan key:generate
	php artisan migrate --seed
	npm install

up:
	docker compose up -d

down:
	docker compose down

check: lint stan test

lint:
	./vendor/bin/pint --test

stan:
	./vendor/bin/phpstan analyse --memory-limit=1G

test:
	./vendor/bin/pest --parallel

fresh:
	php artisan migrate:fresh --seed

openapi:
	npx @redocly/cli lint docs/openapi/ventpay-v1.yaml

human:
	@grep -n "⬜" HUMAN-QUEUE.md || echo "Nincs nyitott emberi kapu."
