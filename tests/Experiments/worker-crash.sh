#!/usr/bin/env bash
# Stage 2 experiment (docs/PLAN.md): a worker is killed with SIGKILL while its job is running.
# Does another worker pick the same job up again and finish it?
#
# Runs on a dedicated queue in the test database. Each worker runs in its own container, so the kill is a real,
# ungraceful process death. Usage, from the repository root with the `db` service running:
#
#   tests/Experiments/worker-crash.sh [tries]
#
# `tries` is the number of attempts the job allows (default 3). `queue:work` itself defaults to --tries=1.
#
# Safety: this script runs outside PHPUnit, so tests/TestCase.php does not protect it. It applies its own guard
# before changing anything:
#   - every database setting is passed explicitly and a leftover config cache is ignored (APP_CONFIG_CACHE), so
#     values in .env or bootstrap/cache cannot redirect it;
#   - Laravel (with exactly the settings the workers use) and psql (over TCP, with the same password) must both
#     report a database ending in "_test" and a role that is not a superuser.
# If any check fails it stops before the first write. The target can be overridden with EXPERIMENT_DB_DATABASE,
# EXPERIMENT_DB_USERNAME and EXPERIMENT_DB_PASSWORD; the guard applies to those values too.
set -euo pipefail
cd "$(dirname "$0")/../.."

TRIES="${1:-3}"
DB_NAME="${EXPERIMENT_DB_DATABASE:-campaign_composer_test}"
DB_USER="${EXPERIMENT_DB_USERNAME:-campaign_composer_test}"
DB_PASS="${EXPERIMENT_DB_PASSWORD:-test}"
QUEUE="stage2-worker-crash"
RETRY_AFTER=6 # seconds after which a reserved job counts as abandoned
HOLD=4        # seconds each run holds; kept below RETRY_AFTER
RUNS="experiment_worker_crash_runs"
W1="ccexp-worker-1"
W2="ccexp-worker-2"

export HOST_UID="${HOST_UID:-$(id -u)}" HOST_GID="${HOST_GID:-$(id -g)}" COMPOSE_IGNORE_ORPHANS=true

# Everything that decides where Laravel connects is set here; nothing comes from .env or a cached config.
LARAVEL_ENV=(
    -e APP_CONFIG_CACHE=/tmp/worker-crash-experiment-no-config-cache.php
    -e DB_CONNECTION=pgsql -e DB_URL= -e DB_HOST=db -e DB_PORT=5432
    -e DB_DATABASE="$DB_NAME" -e DB_USERNAME="$DB_USER" -e DB_PASSWORD="$DB_PASS"
    -e DB_QUEUE_CONNECTION= -e DB_QUEUE_TABLE=jobs -e DB_QUEUE_RETRY_AFTER="$RETRY_AFTER"
    -e RUN_MIGRATIONS=false
)

refuse() { echo "REFUSED: $1. Nothing was changed." >&2; exit 2; }
# psql over TCP with the same credentials as Laravel; the container's local socket would skip authentication.
sql() {
    docker compose exec -T -e PGPASSWORD="$DB_PASS" db \
        psql -h 127.0.0.1 -U "$DB_USER" -d "$DB_NAME" -v ON_ERROR_STOP=1 -q "$@"
}
scalar() { sql -Atc "$1"; }
laravel() { docker compose run --rm --no-deps -T "${LARAVEL_ENV[@]}" app "$@"; }
start_worker() {
    docker compose run -d --no-deps -T --name "$1" "${LARAVEL_ENV[@]}" app \
        php artisan queue:work database --queue="$QUEUE" --sleep=1 >/dev/null
}
wait_for() { # <description> <SQL returning t/f> <timeout in seconds>
    local deadline=$((SECONDS + $3))
    until [ "$(scalar "$2")" = "t" ]; do
        if [ "$SECONDS" -ge "$deadline" ]; then echo "Timed out waiting for: $1" >&2; exit 1; fi
        sleep 0.3
    done
}
cleanup() {
    docker rm -f "$W1" "$W2" >/dev/null 2>&1 || true
    sql -c "drop table if exists $RUNS; delete from jobs where queue = '$QUEUE';
            delete from failed_jobs where queue = '$QUEUE';" >/dev/null 2>&1 || true
}

echo "== 0. Guard (read-only): where would Laravel and psql actually connect?"
[[ "$DB_NAME" == *_test ]] || refuse "target database [$DB_NAME] does not end in _test"

laravel_target=$(laravel php <<'PHP' | tail -n 1
<?php
try {
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $db = $app->make('db')->connection();
    $queueDb = $app->make('queue')->connection('database')->getDatabase();
    echo implode(' ', [
        $db->scalar('select current_database()'),
        $db->scalar('select current_user'),
        $db->scalar('select rolsuper from pg_roles where rolname = current_user') ? 'superuser' : 'regular-role',
        $queueDb->scalar('select current_database()'),
    ]), PHP_EOL;
} catch (Throwable $e) {
    echo 'connection-error: ', strtok($e->getMessage(), "\n"), PHP_EOL;
}
PHP
) || true
echo "Laravel -> database, role, role type, queue database: $laravel_target"
[ "$laravel_target" = "$DB_NAME $DB_USER regular-role $DB_NAME" ] || refuse "Laravel would use [$laravel_target]"

psql_target=$(scalar "select current_database() || ' ' || current_user || ' ' ||
    case when rolsuper then 'superuser' else 'regular-role' end from pg_roles where rolname = current_user" 2>&1) || true
echo "psql    -> database, role, role type: $psql_target"
[ "$psql_target" = "$DB_NAME $DB_USER regular-role" ] || refuse "psql would use [$psql_target]"

echo "Guard passed: database [$DB_NAME], role [$DB_USER] (not a superuser)."
trap cleanup EXIT

echo "== 1. Prepare (tries=$TRIES, retry_after=${RETRY_AFTER}s, hold=${HOLD}s); remove leftovers of earlier runs"
cleanup
laravel php artisan migrate --force >/dev/null
sql -c "create table $RUNS (id serial primary key, attempt int not null, worker text not null,
        started_at timestamptz not null default clock_timestamp(), finished_at timestamptz)"
laravel php artisan tinker --execute "dispatch((new Tests\\Experiments\\WorkerCrashProbeJob(tries: $TRIES,
    holdSeconds: $HOLD))->onConnection('database')->onQueue('$QUEUE'));" >/dev/null
sql -c "select id, queue, attempts, reserved_at from jobs where queue = '$QUEUE'"

echo "== 2. Worker 1 starts and takes the job"
start_worker "$W1"
H1=$(docker inspect -f '{{.Config.Hostname}}' "$W1")
wait_for "attempt 1 to start" "select exists (select 1 from $RUNS where attempt = 1)" 90

echo "== 3. The job is running: kill worker 1 with SIGKILL"
docker kill --signal=KILL "$W1" >/dev/null
echo "worker 1 container: $(docker inspect -f '{{.State.Status}}, exit code {{.State.ExitCode}}, restarts {{.RestartCount}}' "$W1")"
sql -c "select id, attempt, worker, started_at, finished_at from $RUNS order by id"
sql -c "select id, attempts, to_timestamp(reserved_at) as reserved_at from jobs where queue = '$QUEUE'"

echo "== 4. Worker 2 starts; the job is offered again once retry_after has passed"
start_worker "$W2"
H2=$(docker inspect -f '{{.Config.Hostname}}' "$W2")
wait_for "the job to leave the queue" "select not exists (select 1 from jobs where queue = '$QUEUE')" 90
docker stop "$W2" >/dev/null

echo "== 5. Records"
sql -c "select id, attempt,
               case worker when '$H1' then 'worker 1' when '$H2' then 'worker 2' else worker end as worker,
               started_at, finished_at
        from $RUNS order by id"
sql -c "select (select started_at from $RUNS where attempt = 2) - (select started_at from $RUNS where attempt = 1)
        as attempt_2_started_after"
echo "jobs rows left on the queue: $(scalar "select count(*) from jobs where queue = '$QUEUE'")"
sql -c "select id, queue, failed_at, split_part(exception, E'\n', 1) as exception
        from failed_jobs where queue = '$QUEUE'"
echo "worker 2 log:"
docker logs "$W2" 2>&1 | sed 's/\x1b\[[0-9;]*m//g' | grep -E "RUNNING|DONE|FAIL" || true

echo "== 6. Checks"
runs=$(scalar "select coalesce(string_agg(attempt || ':' ||
               case worker when '$H1' then 'w1' when '$H2' then 'w2' else '?' end || ':' ||
               case when finished_at is null then 'unfinished' else 'finished' end, ',' order by id), '')
               from $RUNS")
queued=$(scalar "select count(*) from jobs where queue = '$QUEUE'")
failed=$(scalar "select count(*) from failed_jobs where queue = '$QUEUE'")
max_attempts=$(scalar "select count(*) from failed_jobs where queue = '$QUEUE'
                       and exception like '%MaxAttemptsExceededException%'")

if [ "$TRIES" -ge 2 ]; then
    expected="runs=1:w1:unfinished,2:w2:finished queued=0 failed=0"
    actual="runs=$runs queued=$queued failed=$failed"
else
    expected="runs=1:w1:unfinished queued=0 failed=1 max_attempts=1"
    actual="runs=$runs queued=$queued failed=$failed max_attempts=$max_attempts"
fi
echo "expected: $expected"
echo "actual:   $actual"
if [ "$expected" = "$actual" ]; then echo "CHECKS PASSED"; else echo "CHECKS FAILED"; exit 1; fi
