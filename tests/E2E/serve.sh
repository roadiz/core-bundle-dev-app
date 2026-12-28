#!/usr/bin/env bash
#
# Serves the dev application for the browser tests, on a database it DROPS first (`_test` suffix, see
# config/packages/doctrine.yaml). Needs DATABASE_URL and REDIS_DSN. Fixtures only exist in the `test` environment,
# but its sessions and logins are mocks: pages are served in `prod`, with the assets committed in RoadizRozierBundle.

set -euo pipefail
cd "$(dirname "$0")/../.."
# The `_test` suffix is added before the query string: without one, scenarios would run on the real database.
[[ "${DATABASE_URL:?}" == *\?* ]] || { echo 'DATABASE_URL needs a query string (serverVersion)' >&2; exit 1; }
export APP_DEBUG=0 APP_SECRET=e2e-tests MAILER_DSN=null://null MESSENGER_TRANSPORT_DSN=sync://
console() { php -d memory_limit=-1 bin/console --no-interaction --no-ansi "$@"; }

rm -rf var/cache/test var/cache/prod
export APP_ENV=test
console doctrine:database:drop --if-exists --force
console doctrine:database:create
console doctrine:migrations:migrate --quiet
console doctrine:fixtures:load
console assets:install --symlink --relative public

# Not the `test` environment: the suffix is no longer added to the database name.
export APP_ENV=prod DATABASE_URL="${DATABASE_URL/\?/_test?}"
# Entities cached by another run have the same identifiers.
console cache:pool:clear --all
mkdir -p var/log

# variables_order: the environment wins over .env files. The log holds every request and the errors of the application.
export PHP_CLI_SERVER_WORKERS=4
exec php -d variables_order=EGPCS -d memory_limit=512M -d upload_max_filesize=20M -d post_max_size=20M \
    -S "0.0.0.0:${PORT:-8090}" -t public tests/E2E/router.php 2> var/log/e2e.log
