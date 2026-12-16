\set ON_ERROR_STOP on
SELECT EXISTS (SELECT FROM pg_roles WHERE rolname = 'bortjournal') AS role_exists \gset
\if :role_exists
    \echo 'Role bortjournal already exists. Its password will stay unchanged.'
\else
    CREATE ROLE bortjournal LOGIN;
    \password bortjournal
\endif

SELECT 'CREATE DATABASE bortjournal OWNER bortjournal'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'bortjournal') \gexec
SELECT 'CREATE DATABASE bortjournal_test OWNER bortjournal'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'bortjournal_test') \gexec

SELECT datname, pg_get_userbyid(datdba) AS owner
FROM pg_database WHERE datname IN ('bortjournal', 'bortjournal_test');
