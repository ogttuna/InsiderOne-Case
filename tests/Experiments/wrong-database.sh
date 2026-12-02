#!/usr/bin/env bash
# The test environments' guards (DECISIONS.md §7), tried on a temporary database server: old settings that point
# somewhere else must stop the migrations, the seed, the workers and the tests before they write anything.
#
#   - The isolated end-to-end stack (compose.e2e.yaml): its app service (migrations, seed, server) and its queue
#     worker are started with settings that point to the temporary server, once through environment variables and
#     once through a leftover config cache. docker/e2e/assert-isolated-database.php must stop them.
#   - PHPUnit, with a leftover config cache that points to the temporary server: once to a database that is not a
#     test database, once to one that looks like one (its name ends in "_test", its role is not a superuser) but is
#     not the one phpunit.xml names. tests/TestCase.php must stop them.
#
# Afterwards the temporary server's databases must still hold no table at all.
#
# Usage, from the repository root (Docker running; the PHP image built, e.g. by `make up` or `make e2e`):
#
#   tests/Experiments/wrong-database.sh
#
# Safety: everything runs in a Compose project of its own (ccexp-wrong-database) with its own network and volume,
# removed at the end together with the temporary server and the config caches made here. The development and the
# end-to-end stacks are never addressed.
set -euo pipefail
cd "$(dirname "$0")/../.."

PROJECT=ccexp-wrong-database
C=(docker compose -p "$PROJECT" -f compose.yaml -f compose.e2e.yaml)
TARGET=ccexp-wrong-database-target # the temporary server; reachable by this name in the project's network
CACHES=storage/experiments/wrong-database
export HOST_UID="${HOST_UID:-$(id -u)}" HOST_GID="${HOST_GID:-$(id -g)}"

FAILED=0
refuse() { echo "REFUSED: $1. Nothing was changed." >&2; exit 2; }
step() { echo; echo "== $*"; }
pass() { echo "PASS  $*"; }
fail() { echo "FAIL  $*"; FAILED=1; }
tables() { docker exec "$TARGET" psql -U wrong -d "$1" -qAt -c "select count(*) from pg_tables where schemaname = 'public'"; }
cleanup() {
    docker rm -f "$TARGET" >/dev/null 2>&1 || true
    "${C[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
    rm -rf "$CACHES"
}

# Runs a service of the e2e stack (its own command unless one is given) and checks that it stopped at the guard.
expect_refused() {
    local label=$1 db=$2
    shift 2
    local output status
    set +e
    output=$("${C[@]}" run --rm --no-deps "$@" 2>&1)
    status=$?
    set -e
    echo "$output" | grep -E 'REFUSED|Refusing|isolated database confirmed|Migrating|Seeding|Processing' | head -n 3 | sed 's/^/      /'
    if [ "$status" -ne 0 ] && echo "$output" | grep -qE 'REFUSED|Refusing to run tests' && [ "$(tables "$db")" = 0 ]; then
        pass "$label: stopped before writing (exit $status), $db still has no table"
    else
        fail "$label: exit $status, tables in $db: $(tables "$db")"
    fi
}

step "0. Guard: this script's own project, never the development or the end-to-end one"
[ "$("${C[@]}" config 2>/dev/null | head -n 1)" = "name: $PROJECT" ] || refuse "compose does not resolve to project $PROJECT"
trap cleanup EXIT
cleanup
mkdir -p "$CACHES"

step "1. A temporary database server, not marked as the isolated one"
"${C[@]}" run -d --no-deps --name "$TARGET" \
    -e POSTGRES_DB=wrong_target -e POSTGRES_USER=wrong -e POSTGRES_PASSWORD=wrong db postgres >/dev/null
# Its init script (docker/postgres/initdb) also creates wrong_target_test with a non-superuser role of that name.
for _ in $(seq 1 60); do
    [ "$(docker logs "$TARGET" 2>&1 | grep -c 'ready to accept connections')" -ge 2 ] && break
    sleep 1
done
echo "databases: $(docker exec "$TARGET" psql -U wrong -d wrong_target -qAt -c "select string_agg(datname, ', ' order by datname) from pg_database where not datistemplate")"
echo "tables: wrong_target $(tables wrong_target), wrong_target_test $(tables wrong_target_test)"

WRONG=(-e DB_HOST="$TARGET" -e DB_DATABASE=wrong_target -e DB_USERNAME=wrong -e DB_PASSWORD=wrong)
cache_for() { # a config cache made with old settings that point to the temporary server
    local file=$1
    shift
    "${C[@]}" run --rm --no-deps -e APP_CONFIG_CACHE="/var/www/html/$CACHES/$file" -e DB_HOST="$TARGET" "$@" app php artisan config:cache >/dev/null
}

step "2. The end-to-end stack with old settings in its environment"
expect_refused "app (migrations, seed, server)" wrong_target "${WRONG[@]}" app
expect_refused "queue worker" wrong_target "${WRONG[@]}" queue

step "3. The end-to-end stack with its own settings, but a leftover config cache that points elsewhere"
cache_for stale-e2e.php -e DB_DATABASE=wrong_target -e DB_USERNAME=wrong -e DB_PASSWORD=wrong
expect_refused "app (migrations, seed, server)" wrong_target -e APP_CONFIG_CACHE="/var/www/html/$CACHES/stale-e2e.php" app
expect_refused "queue worker" wrong_target -e APP_CONFIG_CACHE="/var/www/html/$CACHES/stale-e2e.php" queue

step "4. PHPUnit with a leftover config cache that points elsewhere"
expect_refused "tests, cache pointing to wrong_target" wrong_target \
    -e APP_CONFIG_CACHE="/var/www/html/$CACHES/stale-e2e.php" app php artisan test --filter=TestDatabaseTest
cache_for stale-test.php -e DB_DATABASE=wrong_target_test -e DB_USERNAME=wrong_target_test -e DB_PASSWORD=test
expect_refused "tests, cache pointing to wrong_target_test (looks like a test database)" wrong_target_test \
    -e APP_CONFIG_CACHE="/var/www/html/$CACHES/stale-test.php" app php artisan test --filter=TestDatabaseTest

step "5. Result"
echo "tables: wrong_target $(tables wrong_target), wrong_target_test $(tables wrong_target_test)"
if [ "$FAILED" = 0 ]; then echo "all guards held"; else echo "a guard did not hold"; fi
exit "$FAILED"
