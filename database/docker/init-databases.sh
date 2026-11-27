#!/bin/sh
# Runs once, on a brand-new Postgres volume. Creates the app and test databases,
# each owned by its own non-superuser role. Names and passwords come from .env.
set -eu
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres <<'SQL'
\getenv app_database DB_DATABASE
\getenv app_user DB_USERNAME
\getenv app_password DB_PASSWORD
\getenv test_database DB_TEST_DATABASE
\getenv test_user DB_TEST_USERNAME
\getenv test_password DB_TEST_PASSWORD
CREATE ROLE :"app_user" LOGIN PASSWORD :'app_password' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE :"app_database" OWNER :"app_user";
CREATE ROLE :"test_user" LOGIN PASSWORD :'test_password' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE :"test_database" OWNER :"test_user";
REVOKE CONNECT ON DATABASE :"app_database" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"app_database" TO :"app_user";
REVOKE CONNECT ON DATABASE :"test_database" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"test_database" TO :"test_user";
SQL
