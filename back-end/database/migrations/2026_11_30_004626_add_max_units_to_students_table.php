<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// MIGRATION: the most units a student may enroll in one term (default 23).
// The registrar can change it per student (example: an overload of 26, or fewer for an irregular student).
// A trigger (next migrations) refuses an enrollment that goes over this number.
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_units')->default(23);
        });

        DB::statement('ALTER TABLE students ADD CONSTRAINT students_max_units_check CHECK (max_units BETWEEN 1 AND 40)');

        // GRANTs for this migration (the new column is covered by the table grant)
        DB::unprepared(<<<'SQL'
        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON students TO ccc_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_readonly') THEN
                GRANT SELECT ON students TO ccc_readonly;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE students DROP CONSTRAINT IF EXISTS students_max_units_check');
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('max_units');
        });
    }
};