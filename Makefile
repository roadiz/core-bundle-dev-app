phpstan:
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" vendor/bin/phpstan analyse -c phpstan.neon

check-architecture:
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" vendor/bin/deptrac analyse --config-file=deptrac.yaml --ansi --no-progress

audit:
	docker compose run --no-deps --rm --entrypoint= app composer audit --abandoned=report --format=plain
	docker run --rm -e GOTOOLCHAIN=auto -v ./lib/Cli:/src -w /src golang:1.26 go run golang.org/x/vuln/cmd/govulncheck@latest ./...

test:
	docker compose run --no-deps --rm --entrypoint= app vendor/bin/requirements-checker
	docker compose run --no-deps --rm --entrypoint= app vendor/bin/monorepo-builder validate
	docker compose run --no-deps --rm --entrypoint= app composer audit --abandoned=report --format=plain --locked
	make phpstan
	make rector_test
	make check-architecture
	make check
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" bin/console lint:twig ./lib/Documents/src/Resources/views
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" bin/console lint:twig ./lib/RoadizCoreBundle/templates
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" bin/console lint:twig ./lib/RoadizRozierBundle/templates
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" bin/console lint:twig ./lib/RoadizTwoFactorBundle/templates
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" bin/console lint:twig ./lib/RoadizUserBundle/templates
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" bin/console lint:twig ./lib/RoadizApiBundle/templates
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" bin/console lint:xliff ./lib/DocGenerator/src/Resources/translations ./lib/RoadizApiBundle/translations ./lib/RoadizCoreBundle/translations ./lib/RoadizRozierBundle/translations ./lib/RoadizTwoFactorBundle/translations ./lib/RoadizUserBundle/translations
	make phpunit

rector_test:
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" vendor/bin/rector process --dry-run

rector:
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" vendor/bin/rector process
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" vendor/bin/php-cs-fixer fix --ansi -vvv

check:
	docker compose run --no-deps --rm --entrypoint= app php -d "memory_limit=-1" vendor/bin/php-cs-fixer check --ansi -vvv

phpunit:
	docker compose --profile=tests up -d mariadb-test db-test redis varnish
	sleep 10
	# Flush Doctrine 2nd-level cache (Redis) to avoid cross-run pollution
	-docker compose exec -T redis redis-cli FLUSHALL
	# Test with MariaDB 11.8.3
	# Drop any leftover DB first — named volumes survive --force-recreate, so prior runs may leave state behind
	-docker compose run --rm --no-deps --entrypoint= -e "DATABASE_URL=mysql://db_user:db_password@mariadb-test/db_name?serverVersion=mariadb-11.8.3&charset=utf8mb4" -e "APP_ENV=test" app bin/console -e test doctrine:database:drop --if-exists --force
	docker compose run --rm --no-deps --entrypoint= -e "DATABASE_URL=mysql://db_user:db_password@mariadb-test/db_name?serverVersion=mariadb-11.8.3&charset=utf8mb4" -e "APP_ENV=test" -e "SYMFONY_DEPRECATIONS_HELPER=max[total]=999999" -e "XDEBUG_MODE=coverage" app php -d "memory_limit=-1" vendor/bin/phpunit -v
	docker compose run --rm --no-deps --entrypoint= -e "DATABASE_URL=mysql://db_user:db_password@mariadb-test/db_name?serverVersion=mariadb-11.8.3&charset=utf8mb4" -e "APP_ENV=test" app bin/console -e test doctrine:database:drop --force
	# Test with MySQL 8.4.7
	-docker compose exec -T redis redis-cli FLUSHALL
	-docker compose run --rm --no-deps --entrypoint= -e "DATABASE_URL=mysql://db_user:db_password@db-test/db_name?serverVersion=8.4.7&charset=utf8mb4" -e "APP_ENV=test" app bin/console -e test doctrine:database:drop --if-exists --force
	docker compose run --rm --no-deps --entrypoint= -e "DATABASE_URL=mysql://db_user:db_password@db-test/db_name?serverVersion=8.4.7&charset=utf8mb4" -e "APP_ENV=test" -e "SYMFONY_DEPRECATIONS_HELPER=max[total]=999999" -e "XDEBUG_MODE=coverage" app php -d "memory_limit=-1" vendor/bin/phpunit -v
	docker compose run --rm --no-deps --entrypoint= -e "DATABASE_URL=mysql://db_user:db_password@db-test/db_name?serverVersion=8.4.7&charset=utf8mb4" -e "APP_ENV=test" app bin/console -e test doctrine:database:drop --force
	docker compose --profile=tests down mariadb-test db-test

upgrade-test:
	docker compose --profile=tests up -d mariadb-test redis varnish
	sleep 10
	docker compose run --rm --no-deps --entrypoint= -e "DATABASE_URL=mysql://db_user:db_password@mariadb-test/db_name?serverVersion=mariadb-11.8.3&charset=utf8mb4" app tests/Upgrade/upgrade.sh
	docker compose --profile=tests down mariadb-test

requirements:
	docker compose run --no-deps --rm --entrypoint= app vendor/bin/requirements-checker
	docker compose run --no-deps --rm --entrypoint= app vendor/bin/monorepo-builder validate

bash:
	docker compose exec app bash --login

cache :
	docker compose exec app php bin/console cache:clear
	docker compose exec app bin/console cache:pool:clear cache.global_clearer
	# Force workers to restart
	docker compose exec app php bin/console messenger:stop-workers
    # Restart app, worker and scheduler containers when using frankenphp
	docker compose up -d --force-recreate nginx app worker scheduler

migrate:
	docker compose exec app php bin/console doctrine:migrations:migrate
	docker compose exec app php bin/console app:migrate

update:
	docker compose exec app php bin/console doctrine:migrations:migrate -n
	docker compose exec app php bin/console app:install

build_assets:
	docker compose run --rm --no-deps --entrypoint= node pnpm install --frozen-lockfile
	docker compose run --rm --no-deps --entrypoint= node pnpm build
	make cache

fixtures:
	docker compose exec app php bin/console doctrine:fixtures:load -n --purge-exclusions=users --purge-exclusions=usergroups --purge-exclusions=users_groups
