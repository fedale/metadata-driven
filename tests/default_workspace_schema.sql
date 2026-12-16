-- The default workspace's schema is data_<id>, and its id is random: the tests' database names it
-- "data", so that the tests can name its tables. Run by `make db-test`, after the migrations.
DO $$
DECLARE
    current_name TEXT := (SELECT data_schema FROM core.workspace WHERE slug = 'default');
BEGIN
    IF current_name <> 'data' THEN
        EXECUTE format('ALTER SCHEMA %I RENAME TO data', current_name);
        UPDATE core.workspace SET data_schema = 'data' WHERE slug = 'default';
    END IF;
END
$$
