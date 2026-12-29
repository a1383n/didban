.PHONY: setup build up down migrate logs test lint demo
setup:
	composer setup
build:
	docker compose build web
up:
	docker compose up -d
down:
	docker compose down
migrate:
	docker compose run --rm web php artisan migrate --force --no-interaction
logs:
	docker compose logs -f
test:
	npm test
	php artisan test --compact --no-interaction
lint:
	npm run lint
	npm run check
	npm run types:check
	vendor/bin/phpstan analyse
demo:
	./tests/demo.sh

.PHONY: stack-test benchmark
stack-test:
	docker build -t didban:local .
	./tests/stack.sh
benchmark:
	DIDBAN_BENCHMARK=1 vendor/bin/pest tests/Feature/LoadTest.php --compact
