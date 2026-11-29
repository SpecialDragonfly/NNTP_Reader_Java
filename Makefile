.PHONY: up down logs probe test

# Local files that are git-ignored; created from the committed examples on first use.
.env:
	cp .env.example .env

config/config.yml:
	cp config/config.example.yml config/config.yml

up: .env config/config.yml
	docker compose up -d --build
	@echo "Open http://localhost:8000"

down:
	docker compose down

logs:
	docker compose logs -f

# One-shot provider check: CAPABILITIES, LIST ACTIVE, GROUP + OVER. Usage: make probe [GROUP=name]
probe: .env config/config.yml
	docker compose run --rm --no-deps --build backend probe $(GROUP)

test:
	cd backend && mvn -B verify
	cd frontend && composer install --no-interaction && vendor/bin/phpunit
