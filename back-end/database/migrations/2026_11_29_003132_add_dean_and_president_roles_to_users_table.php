<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// MIGRATION: adds the two new roles of the enrollment approval flow (dean and president).
// users.role was a free text column, so a CHECK constraint now lists every allowed role.
// The database refuses any other value, even if the Laravel code is bypassed.
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
        ALTER TABLE users ADD CONSTRAINT users_role_check
            CHECK (role IN ('student', 'faculty', 'registrar', 'admin', 'dean', 'president'))
        SQL);

        // GRANTs for this migration (nothing new was created, but the rights are stated again on purpose)
        DB::unprepared(<<<'SQL'
        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON users TO ccc_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_readonly') THEN
                GRANT SELECT ON users TO ccc_readonly;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
    }
};