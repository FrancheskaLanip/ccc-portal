<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// MIGRATION: enrollment periods. The registrar sets, for each term, the day enrollment opens and the
// day it closes (both days included). Students can only send a request while the period is open.
//   - one period per term (unique school_year + semester)
//   - closes_on cannot be before opens_on (CHECK)
//   - two periods cannot overlap (EXCLUDE constraint on the date range), so only one term is open at a time
//   - enrollment_is_open(): "is enrollment open today?", using Philippine time (Asia/Manila),
//     because the database server runs in UTC
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_periods', function (Blueprint $table) {
            $table->id();
            $table->string('school_year', 9);     // 2026-2027
            $table->string('semester', 10);       // 1st, 2nd, Summer
            $table->date('opens_on');
            $table->date('closes_on');
            $table->timestamps();

            $table->unique(['school_year', 'semester']);
        });

        DB::unprepared(<<<'SQL'
        ALTER TABLE enrollment_periods ADD CONSTRAINT enrollment_periods_semester_check
            CHECK (semester IN ('1st', '2nd', 'Summer'));
        ALTER TABLE enrollment_periods ADD CONSTRAINT enrollment_periods_dates_check
            CHECK (closes_on >= opens_on);

        -- No two periods may share a day. '[]' = both the first and the last day are included.
        ALTER TABLE enrollment_periods ADD CONSTRAINT enrollment_periods_no_overlap
            EXCLUDE USING gist (daterange(opens_on, closes_on, '[]') WITH &&);

        -- Is enrollment for this term open today (Philippine date)?
        CREATE OR REPLACE FUNCTION enrollment_is_open(p_school_year text, p_semester text) RETURNS boolean
        LANGUAGE sql STABLE AS $$
            SELECT EXISTS (
                SELECT 1 FROM enrollment_periods
                 WHERE school_year = p_school_year
                   AND semester = p_semester
                   AND (now() AT TIME ZONE 'Asia/Manila')::date BETWEEN opens_on AND closes_on
            );
        $$;

        -- RLS: everyone logged in may read the periods; only the registrar and admin may change them
        ALTER TABLE enrollment_periods ENABLE ROW LEVEL SECURITY;

        CREATE POLICY periods_read_all ON enrollment_periods FOR SELECT
            USING (true);

        CREATE POLICY periods_staff_write ON enrollment_periods FOR ALL
            USING      (current_setting('app.role', true) IN ('admin', 'registrar'))
            WITH CHECK (current_setting('app.role', true) IN ('admin', 'registrar'));

        -- GRANTs for this migration
        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON enrollment_periods TO ccc_app;
                GRANT USAGE, SELECT ON SEQUENCE enrollment_periods_id_seq TO ccc_app;
                GRANT EXECUTE ON FUNCTION enrollment_is_open(text, text) TO ccc_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_readonly') THEN
                GRANT SELECT ON enrollment_periods TO ccc_readonly;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS enrollment_is_open(text, text)');
        Schema::dropIfExists('enrollment_periods');
    }
};