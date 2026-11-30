-- SUPABASE ROLES (production). Same idea as roles.sql, for Supabase.
-- Run this ONCE in the Supabase Dashboard > SQL Editor, BEFORE the first migration.
-- 1) Replace the two passwords below IN THE SQL EDITOR (never save real passwords in this file).
-- 2) Click Run. Then put the same passwords in your .env.production on your PC.
-- On Supabase the database is called "postgres", and the SQL Editor runs as the "postgres" role,
-- which also runs the migrations (DB_ADMIN_USERNAME=postgres.YOUR-PROJECT-REF), so it owns the tables.

-- ccc_app is for the Laravel app, ccc_readonly is for viewing only
CREATE ROLE ccc_app LOGIN PASSWORD 'TYPE-THE-APP-PASSWORD-IN-THE-EDITOR';
CREATE ROLE ccc_readonly LOGIN PASSWORD 'TYPE-THE-READONLY-PASSWORD-IN-THE-EDITOR';

-- Both roles may connect to the database and see the public schema
GRANT CONNECT ON DATABASE postgres TO ccc_app, ccc_readonly;
GRANT USAGE ON SCHEMA public TO ccc_app, ccc_readonly;

-- Tables made later by the migrations (owned by postgres) get these rights automatically.
-- Each migration also has its own GRANTs, so this is a second safety net.
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ccc_app;
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO ccc_app;
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    GRANT SELECT ON TABLES TO ccc_readonly;

-- CHECK: both roles should be listed, and neither may bypass RLS (rolbypassrls = false)
SELECT rolname, rolcanlogin, rolbypassrls FROM pg_roles WHERE rolname IN ('ccc_app', 'ccc_readonly');