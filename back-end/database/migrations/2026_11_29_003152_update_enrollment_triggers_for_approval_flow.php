<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// MIGRATION: triggers for the enrollment approval flow.
//   1) enrollments_step_check     : only the right role may do each step, in order (no skipping)
//                                   and it stamps who/when on the row
//   2) enrollments_student_schedule_check : a student cannot have two classes at the same time
//   3) enrollments_create_grade   : the blank grade row is now made when a row becomes 'enrolled'
//                                   (before, it was made on every insert; a pending request has no grade)
// The seat check (enrollments_capacity_check) is unchanged: it already counts only 'enrolled' rows.
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        -- 1) STEP CHECK ---------------------------------------------------------------
        -- app.role and app.user_id are set by the SetDatabaseUser middleware on every request.
        CREATE OR REPLACE FUNCTION check_enrollment_step() RETURNS trigger AS $$
        DECLARE
            r   text   := COALESCE(current_setting('app.role', true), '');
            uid bigint := NULLIF(current_setting('app.user_id', true), '')::bigint;
            ok  boolean := false;
        BEGIN
            -- INSERT ----------------------------------------------------------------
            IF TG_OP = 'INSERT' THEN
                IF r = 'student' AND NEW.status = 'pending' THEN
                    ok := true;
                ELSIF r IN ('registrar', 'admin') AND NEW.status = 'enrolled' THEN
                    ok := true;                       -- direct enrollment (1st year, 1st semester)
                    NEW.recorded_by := uid;
                ELSIF r = '' THEN
                    ok := true;                       -- owner connection (seeder, maintenance)
                END IF;

                IF NOT ok THEN
                    RAISE EXCEPTION 'Step not allowed: role "%" cannot create an enrollment with status %', r, NEW.status;
                END IF;

                IF NEW.status = 'pending' THEN
                    NEW.submitted_at := now();
                    NEW.enrolled_at  := NULL;
                ELSIF NEW.status = 'enrolled' THEN
                    NEW.recorded_at := now();
                    NEW.enrolled_at := COALESCE(NEW.enrolled_at, now());
                END IF;
                RETURN NEW;
            END IF;

            -- UPDATE ----------------------------------------------------------------
            IF NEW.status = OLD.status THEN
                RETURN NEW;                           -- status not changed, nothing to check
            END IF;

            IF r = '' THEN
                ok := true;                           -- owner connection
            ELSIF OLD.status = 'pending' AND NEW.status = 'dean_recommended' AND r = 'dean' THEN
                ok := true;  NEW.dean_by := uid;  NEW.dean_at := now();
            ELSIF OLD.status = 'dean_recommended' AND NEW.status = 'approved' AND r = 'president' THEN
                ok := true;  NEW.president_by := uid;  NEW.president_at := now();
            ELSIF OLD.status = 'approved' AND NEW.status = 'enrolled' AND r IN ('registrar', 'admin') THEN
                ok := true;  NEW.recorded_by := uid;  NEW.recorded_at := now();  NEW.enrolled_at := now();
            ELSIF NEW.status = 'rejected' AND (
                     (OLD.status = 'pending'          AND r = 'dean')
                  OR (OLD.status = 'dean_recommended' AND r = 'president')
                  OR (OLD.status = 'approved'         AND r IN ('registrar', 'admin'))) THEN
                ok := true;  NEW.rejected_by := uid;  NEW.rejected_at := now();
            ELSIF OLD.status = 'rejected' AND NEW.status = 'pending' AND r = 'student' THEN
                -- the student sends the request again: start the flow over
                ok := true;
                NEW.submitted_at := now();
                NEW.dean_by := NULL;      NEW.dean_at := NULL;
                NEW.president_by := NULL; NEW.president_at := NULL;
                NEW.rejected_by := NULL;  NEW.rejected_at := NULL;
                NEW.remarks := NULL;
            ELSIF OLD.status = 'enrolled' AND NEW.status = 'dropped' AND r IN ('registrar', 'admin') THEN
                ok := true;
            ELSIF OLD.status = 'dropped' AND NEW.status = 'enrolled' AND r IN ('registrar', 'admin') THEN
                ok := true;
            END IF;

            IF NOT ok THEN
                RAISE EXCEPTION 'Step not allowed: role "%" cannot change % to %', r, OLD.status, NEW.status;
            END IF;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER enrollments_step_check
        BEFORE INSERT OR UPDATE OF status ON enrollments
        FOR EACH ROW EXECUTE FUNCTION check_enrollment_step();

        -- 2) STUDENT SCHEDULE CONFLICT ------------------------------------------------
        -- Compares the new section with the student's other ACTIVE rows (pending up to enrolled)
        -- in the same school year and semester. Dropped and rejected rows are ignored.
        CREATE OR REPLACE FUNCTION check_student_schedule_conflict() RETURNS trigger AS $$
        DECLARE
            clash text;
        BEGIN
            IF NEW.status NOT IN ('pending', 'dean_recommended', 'approved', 'enrolled') THEN
                RETURN NEW;
            END IF;

            SELECT s.code INTO clash
              FROM class_sections ns
              JOIN class_sections cs ON cs.school_year = ns.school_year
                                    AND cs.semester    = ns.semester
                                    AND cs.day         = ns.day
                                    AND cs.start_time  < ns.end_time      -- two times overlap when each
                                    AND cs.end_time    > ns.start_time    -- starts before the other ends
              JOIN enrollments e ON e.class_section_id = cs.id
              JOIN subjects s    ON s.id = cs.subject_id
             WHERE ns.id = NEW.class_section_id
               AND e.student_id = NEW.student_id
               AND e.id IS DISTINCT FROM NEW.id
               AND e.status IN ('pending', 'dean_recommended', 'approved', 'enrolled')
             LIMIT 1;

            IF clash IS NOT NULL THEN
                RAISE EXCEPTION 'Schedule conflict: the student already has % at that time', clash;
            END IF;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER enrollments_student_schedule_check
        BEFORE INSERT OR UPDATE OF status, class_section_id ON enrollments
        FOR EACH ROW EXECUTE FUNCTION check_student_schedule_conflict();

        -- 3) BLANK GRADE ROW, only for official enrollments -------------------------------
        DROP TRIGGER IF EXISTS enrollments_create_grade ON enrollments;

        CREATE OR REPLACE FUNCTION create_blank_grade() RETURNS trigger AS $$
        BEGIN
            -- ON CONFLICT: a re-enrolled student already has a grade row, so keep it
            INSERT INTO grades (enrollment_id, created_at, updated_at)
            VALUES (NEW.id, now(), now())
            ON CONFLICT (enrollment_id) DO NOTHING;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER enrollments_create_grade
        AFTER INSERT OR UPDATE OF status ON enrollments
        FOR EACH ROW WHEN (NEW.status = 'enrolled')
        EXECUTE FUNCTION create_blank_grade();

        -- GRANTs for this migration
        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT EXECUTE ON FUNCTION check_enrollment_step(), check_student_schedule_conflict(), create_blank_grade() TO ccc_app;
                GRANT SELECT, INSERT, UPDATE ON grades TO ccc_app;
                GRANT USAGE, SELECT ON SEQUENCE grades_id_seq TO ccc_app;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
        DROP TRIGGER IF EXISTS enrollments_step_check ON enrollments;
        DROP TRIGGER IF EXISTS enrollments_student_schedule_check ON enrollments;
        DROP FUNCTION IF EXISTS check_enrollment_step();
        DROP FUNCTION IF EXISTS check_student_schedule_conflict();

        -- Put the old blank-grade trigger back (one grade row on every insert)
        DROP TRIGGER IF EXISTS enrollments_create_grade ON enrollments;
        CREATE OR REPLACE FUNCTION create_blank_grade() RETURNS trigger AS $$
        BEGIN
            INSERT INTO grades (enrollment_id, created_at, updated_at) VALUES (NEW.id, now(), now());
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;
        CREATE TRIGGER enrollments_create_grade
        AFTER INSERT ON enrollments
        FOR EACH ROW EXECUTE FUNCTION create_blank_grade();
        SQL);
    }
};