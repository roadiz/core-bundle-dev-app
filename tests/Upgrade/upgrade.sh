#!/usr/bin/env bash
#
# Smoke test: upgrade a Roadiz 2.7 database with bin/console, as a project does (docs/developer/upgrade/2.8.md).
# Stops at the first error. Needs DATABASE_URL, REDIS_DSN and VARNISH_URL: use `make upgrade-test` locally.
# APP_ENV is always `test`: the database it drops has the `_test` suffix of config/packages/doctrine.yaml.
#
# To regenerate 2.7-schema.sql, in a checkout of the last 2.7 tag, after `composer install`, with DATABASE_URL set to
# an empty MySQL 8.4 database (its dump loads in MariaDB too), then restore the first comment line of the file:
#
#   bin/console doctrine:migrations:migrate -n
#   dump() { mysqldump --compact --skip-extended-insert --set-gtid-purged=OFF --no-tablespaces "$@" | sed '/^\/\*!/d'; }
#   { dump --no-data db_name; dump --no-create-info db_name doctrine_migration_versions; } > 2.7-schema.sql

set -euo pipefail
cd "$(dirname "$0")/../.."
export APP_ENV=test APP_DEBUG=0
fixtures=tests/Upgrade

step() { printf '\n=== %s\n' "$*"; }
fail() { printf '\nFAILED: %s\n' "$*" >&2; exit 1; }
console() { php -d memory_limit=-1 bin/console --no-interaction --no-ansi "$@"; }

# Without debug, commands run faster but never rebuild a container compiled from older sources.
rm -rf var/cache/test

step 'Import the 2.7 database'
console doctrine:database:drop --if-exists --force
console doctrine:database:create
php -r '
    require "vendor/autoload.php";
    (new Symfony\Component\Dotenv\Dotenv())->bootEnv(".env");
    $kernel = new App\Kernel("test", false);
    $kernel->boot();
    $connection = $kernel->getContainer()->get("doctrine")->getConnection();
    foreach (["schema" => 0, "data" => 1] as $file => $foreignKeyChecks) {
        $connection->executeStatement("SET FOREIGN_KEY_CHECKS = $foreignKeyChecks");
        foreach (preg_split("/;\R/", trim(file_get_contents("$argv[1]/2.7-$file.sql"))) as $statement) {
            $connection->executeStatement($statement);
        }
    }
' "$fixtures"
# Entities cached by another run have the same identifiers.
console cache:pool:clear cache.global_clearer

step 'doctrine:migrations:migrate'
console doctrine:migrations:migrate

step 'doctrine:schema:validate'
# Exit code 2: valid mapping, database not in sync. The only difference accepted is the table of the `failed` Messenger
# transport, created on the first failure.
status=0
output=$(console doctrine:schema:validate -v 2>&1) || status=$?
echo "$output"
case $status in
    0) ;;
    2)
        grep -q ' 1 schema diff(s) detected' <<< "$output" && grep -q '^ *CREATE TABLE messenger_messages ' <<< "$output" \
            || fail 'the migrated schema does not match the mapping'
        ;;
    *) fail "doctrine:schema:validate exited with $status" ;;
esac

step 'generate:nsentities'
before=$(mktemp -d)
trap 'rm -rf "$before"' EXIT
cp -R src/GeneratedEntity/. "$before"
console generate:nsentities
diff -r "$before" src/GeneratedEntity || fail 'generate:nsentities changed src/GeneratedEntity: commit the generated classes'

step 'nodes:empty-trash'
console nodes:empty-trash

step 'api:token:create'
# The output holds the secret: never print it.
output=$(console api:token:create editor --name=upgrade-test --expires=1 2>&1) || fail "$(grep -v rzp_ <<< "$output")"
grep -q '^rzp_' <<< "$output" || fail 'api:token:create returned no token'
echo OK

step 'users:create'
output=$(console users:create upgrade --email=upgrade@example.org --back-end --super-admin 2>&1) || fail "$output"
echo OK

step 'cache:clear'
console cache:clear

step 'Check the migrated data'
output=$(console dbal:run-sql --force-fetch -- "$(< $fixtures/assertions.sql)")
echo "$output"
grep -q 'empty result set' <<< "$output" || fail 'migrated data differs'

printf '\nUpgrade from 2.7 succeeded.\n'
