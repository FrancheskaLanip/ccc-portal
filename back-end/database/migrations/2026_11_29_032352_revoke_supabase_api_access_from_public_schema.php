<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// MIGRATION: lock the public schema to OUR roles only.
// Supabase gives its REST API roles ("anon" = anyone with the public key, "authenticated") rights on
// every table in "public". Our app does not use the Supabase API, and some tables (users with password
// hashes, sessions) have no RLS, so those rights must be removed.
// On local PostgreSQL the anon/authenticated roles do not exist, so that part is skipped.
// Functions: EXECUTE is taken away from PUBLIC (everyone) and given only to ccc_app and ccc_readonly.
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        DO $$
        DECLARE
            api_role text;
        BEGIN
            -- 1) Supabase API roles: no rights on our tables, sequences or functions (now and in the future)
            FOREACH api_role IN ARRAY ARRAY['anon', 'authenticated'] LOOP
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = api_role) THEN
                    EXECUTE format('REVOKE ALL ON ALL TABLES IN SCHEMA public FROM %I', api_role);
                    EXECUTE format('REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM %I', api_role);
                    EXECUTE format('REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM %I', api_role);
                    EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM %I', api_role);
                    EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON SEQUENCES FROM %I', api_role);
                    EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON FUNCTIONS FROM %I', api_role);
                END IF;
            END LOOP;

            -- 2) Functions: PostgreSQL lets PUBLIC run every new function by default. Take that away.
            REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA public FROM PUBLIC;
            ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;

            -- GRANTs for this migration: our two roles keep what they need.
            -- (app_student_id() is used inside the RLS policies, so both roles must be able to run it)
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ccc_app;
                GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ccc_app;
                GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO ccc_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_readonly') THEN
                GRANT SELECT ON ALL TABLES IN SCHEMA public TO ccc_readonly;
                GRANT EXECUTE ON FUNCTION app_student_id() TO ccc_readonly;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
        -- Give PUBLIC back the default right to run functions.
        -- (The Supabase API rights are NOT given back on purpose: they were a security hole.)
        GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO PUBLIC;
        ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT EXECUTE ON FUNCTIONS TO PUBLIC;
        SQL);
    }
};