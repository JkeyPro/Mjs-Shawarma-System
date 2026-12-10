
-- Enable geographic and spatial database functionality.
\getenv app_password SHAWARMA_APP_PASSWORD
\getenv migrator_password SHAWARMA_MIGRATOR_PASSWORD
\getenv test_password SHAWARMA_TEST_PASSWORD
\getenv primary_database POSTGRES_DB

SELECT format('CREATE ROLE shawarma_app LOGIN PASSWORD %L', :'app_password') \gexec
SELECT format('CREATE ROLE shawarma_migrator LOGIN PASSWORD %L', :'migrator_password') \gexec
SELECT format('CREATE ROLE shawarma_test LOGIN PASSWORD %L', :'test_password') \gexec

SELECT format('GRANT ALL PRIVILEGES ON DATABASE %I TO shawarma_migrator', :'primary_database') \gexec
GRANT USAGE, CREATE ON SCHEMA public TO shawarma_migrator;
GRANT USAGE ON SCHEMA public TO shawarma_app;

CREATE DATABASE shawarma_test OWNER shawarma_test;

CREATE EXTENSION IF NOT EXISTS postgis;

-- Enable GiST indexing support for scalar values.
CREATE EXTENSION IF NOT EXISTS btree_gist;

\connect shawarma_test
GRANT USAGE, CREATE ON SCHEMA public TO shawarma_test;
CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS btree_gist;
