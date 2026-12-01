#!/bin/sh
# Creates the test database and a test-only role that cannot connect to the development database,
# so a misconfigured test run cannot reach development data.
#
# Runs automatically when the database volume is first initialised. It is safe to re-run on an existing volume
# (the test database is disposable and is recreated):
#   docker compose exec db sh /docker-entrypoint-initdb.d/10-create-test-database.sh
set -eu

TEST_NAME="${POSTGRES_DB}_test"
TEST_PASSWORD="test" # must match DB_PASSWORD in phpunit.xml

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<-EOSQL
    DROP DATABASE IF EXISTS "${TEST_NAME}" WITH (FORCE);
    DROP ROLE IF EXISTS "${TEST_NAME}";

    -- Non-superuser role that owns only the test database.
    CREATE ROLE "${TEST_NAME}" LOGIN PASSWORD '${TEST_PASSWORD}';
    CREATE DATABASE "${TEST_NAME}" OWNER "${TEST_NAME}";

    -- Only roles granted CONNECT explicitly (or superusers) may open the development database.
    REVOKE CONNECT ON DATABASE "${POSTGRES_DB}" FROM PUBLIC;
EOSQL
