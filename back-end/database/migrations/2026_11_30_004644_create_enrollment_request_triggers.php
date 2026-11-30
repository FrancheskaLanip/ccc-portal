<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// MIGRATION: triggers for per-term enrollment.
//   ON enrollment_requests
//     1) enrollment_requests_step_check : only the right role may do each step, in order; stamps who/when
//     2) enrollment_requests_cascade    : when a request becomes enrolled/rejected, its subject rows follow
//   ON enrollments (the subjects inside a request)
//     3) enrollments_row_check          : a subject row must match its request (same student, same term),
//                                         cannot be added to a request after it was sent, and its status
//                                         can only follow the request (or be dropped / re-enrolled by the registrar)
//     4) enrollments_unit_limit_check   : total units in one term <= students.max_units
//     5) enrollments_student_schedule_check (updated): active rows are now 'pending' and 'enrolled'
// Unchanged: seat check (counts only 'enrolled'), blank grade row (made when a row becomes 'enrolled').
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        -- 1) REQUEST STEP CHECK ---------------------------------------------------------
        -- app.role and app.user_id are set by the SetDatabaseUser middleware on every request.
        CREATE OR REPLACE FUNCTION check_request_step() RETURNS trigger AS $$
        DECLARE
            r   text   := COALESCE(current_setting('app.role', true), '');
            uid bigint := NULLIF(current_setting('app.user_id', true), '')::bigint;
            ok  boolean := false;
        BEGIN
            IF TG_OP = 'INSERT' THEN
                IF r = 'student' AND NEW.status = 'pending' THEN
                    ok := true;
                    NEW.submitted_at := now();
                ELSIF r IN ('registrar', 'admin') AND NEW.status = 'enrolled' THEN
                    ok := true;                                   -- direct enrollment by the registrar
                    NEW.recorded_by := uid;  NEW.recorded_at := now();
                ELSIF r = '' THEN
                    ok := true;                                   -- owner connection (seeder, maintenance)
                END IF;

                IF NOT ok THEN
                    RAISE EXCEPTION 'Step not allowed: role "%" cannot create a request with status %', r, NEW.status;
                END IF;
                RETURN NEW;
            END IF;

            IF NEW.status = OLD.status THEN
                RETURN NEW;
            END IF;

            IF r = '' THEN
                ok := true;
            ELSIF OLD.status = 'pending' AND NEW.status = 'dean_recommended' AND r = 'dean' THEN
                ok := true;  NEW.dean_by := uid;  NEW.dean_at := now();
            ELSIF OLD.status = 'dean_recommended' AND NEW.status = 'approved' AND r = 'president' THEN
                ok := true;  NEW.president_by := uid;  NEW.president_at := now();
            ELSIF OLD.status = 'approved' AND NEW.status = 'enrolled' AND r IN ('registrar', 'admin') THEN
                ok := true;  NEW.recorded_by := uid;  NEW.recorded_at := now();
            ELSIF NEW.status = 'rejected' AND (
                     (OLD.status = 'pending'          AND r = 'dean')
                  OR (OLD.status = 'dean_recommended' AND r = 'president')
                  OR (OLD.status = 'approved'         AND r IN ('registrar', 'admin'))) THEN
                ok := true;  NEW.rejected_by := uid;  NEW.rejected_at := now();
            END IF;

            IF NOT ok THEN
                RAISE EXCEPTION 'Step not allowed: role "%" cannot change % to %', r, OLD.status, NEW.status;
            END IF;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER enrollment_requests_step_check
        BEFORE INSERT OR UPDATE OF status ON enrollment_requests
        FOR EACH ROW EXECUTE FUNCTION check_request_step();

        -- 2) CASCADE: the subjects follow their request ----------------------------------
        -- SECURITY DEFINER: runs as the table owner, so the dean or president (who have no
        -- right to update subject rows) can still reject a whole request.
        -- The row check (3) still runs and only lets a row follow its request.
        CREATE OR REPLACE FUNCTION cascade_request_status() RETURNS trigger
        LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
        BEGIN
            UPDATE enrollments
               SET status = NEW.status, updated_at = now()
             WHERE enrollment_request_id = NEW.id
               AND status = 'pending';
            RETURN NEW;
        END;
        $$;

        CREATE TRIGGER enrollment_requests_cascade
        AFTER UPDATE OF status ON enrollment_requests
        FOR EACH ROW WHEN (NEW.status IN ('enrolled', 'rejected'))
        EXECUTE FUNCTION cascade_request_status();

        -- 3) SUBJECT ROW CHECK ------------------------------------------------------------
        CREATE OR REPLACE FUNCTION check_enrollment_row() RETURNS trigger AS $$
        DECLARE
            r   text := COALESCE(current_setting('app.role', true), '');
            req enrollment_requests%ROWTYPE;
            sec class_sections%ROWTYPE;
        BEGIN
            -- RLS applies here too: a student only finds their own requests
            SELECT * INTO req FROM enrollment_requests WHERE id = NEW.enrollment_request_id;
            IF NOT FOUND THEN
                RAISE EXCEPTION 'Step not allowed: enrollment request % not found', NEW.enrollment_request_id;
            END IF;

            IF TG_OP = 'INSERT' THEN
                SELECT * INTO sec FROM class_sections WHERE id = NEW.class_section_id;
                IF NEW.student_id <> req.student_id THEN
                    RAISE EXCEPTION 'Step not allowed: the subject and the request belong to different students';
                END IF;
                IF sec.school_year <> req.school_year OR sec.semester <> req.semester THEN
                    RAISE EXCEPTION 'Wrong term: % % is not in the request term % %',
                        sec.school_year, sec.semester, req.school_year, req.semester;
                END IF;

                IF r = '' THEN
                    NULL;                                             -- owner connection
                ELSIF req.status = 'pending' AND NEW.status = 'pending'
                      AND req.submitted_at = now() THEN
                    -- now() is the start time of the CURRENT transaction, so this is only true while
                    -- the request is being created. A sent request cannot get more subjects.
                    NULL;
                ELSIF req.status = 'enrolled' AND NEW.status = 'enrolled' AND r IN ('registrar', 'admin') THEN
                    NULL;                                             -- registrar adds a subject to an enrolled term
                ELSE
                    RAISE EXCEPTION 'Step not allowed: subjects cannot be added to this request (status %)', req.status;
                END IF;

                NEW.enrolled_at := CASE WHEN NEW.status = 'enrolled' THEN now() END;
                RETURN NEW;
            END IF;

            -- UPDATE of status
            IF NEW.status = OLD.status OR r = '' THEN
                RETURN NEW;
            END IF;

            IF OLD.status = 'pending' AND NEW.status IN ('enrolled', 'rejected') AND req.status = NEW.status THEN
                NULL;                                                 -- following the request
            ELSIF OLD.status = 'enrolled' AND NEW.status = 'dropped' AND r IN ('registrar', 'admin') THEN
                NULL;
            ELSIF OLD.status = 'dropped' AND NEW.status = 'enrolled' AND r IN ('registrar', 'admin') THEN
                NULL;
            ELSE
                RAISE EXCEPTION 'Step not allowed: role "%" cannot change a subject from % to %', r, OLD.status, NEW.status;
            END IF;

            IF NEW.status = 'enrolled' AND OLD.status = 'pending' THEN
                NEW.enrolled_at := now();
            END IF;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER enrollments_row_check
        BEFORE INSERT OR UPDATE OF status ON enrollments
        FOR EACH ROW EXECUTE FUNCTION check_enrollment_row();

        -- 4) UNIT LIMIT ------------------------------------------------------------------
        -- Sum of units of the student's active rows (pending + enrolled) in the same term.
        CREATE OR REPLACE FUNCTION check_unit_limit() RETURNS trigger AS $$
        DECLARE
            max_u  int;
            used_u int;
            new_u  int;
        BEGIN
            IF NEW.status NOT IN ('pending', 'enrolled') THEN
                RETURN NEW;
            END IF;

            SELECT max_units INTO max_u FROM students WHERE id = NEW.student_id;
            IF max_u IS NULL THEN
                RAISE EXCEPTION 'Step not allowed: student % not found', NEW.student_id;
            END IF;

            SELECT s.units INTO new_u
              FROM class_sections cs JOIN subjects s ON s.id = cs.subject_id
             WHERE cs.id = NEW.class_section_id;

            SELECT COALESCE(sum(s.units), 0) INTO used_u
              FROM class_sections ns
              JOIN class_sections cs ON cs.school_year = ns.school_year AND cs.semester = ns.semester
              JOIN enrollments e     ON e.class_section_id = cs.id
              JOIN subjects s        ON s.id = cs.subject_id
             WHERE ns.id = NEW.class_section_id
               AND e.student_id = NEW.student_id
               AND e.id IS DISTINCT FROM NEW.id
               AND e.status IN ('pending', 'enrolled');

            IF used_u + new_u > max_u THEN
                RAISE EXCEPTION 'Unit limit: % units is over the maximum of % units', used_u + new_u, max_u;
            END IF;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER enrollments_unit_limit_check
        BEFORE INSERT OR UPDATE OF status ON enrollments
        FOR EACH ROW EXECUTE FUNCTION check_unit_limit();

        -- 5) STUDENT SCHEDULE CONFLICT (active rows are now pending and enrolled) -------------
        CREATE OR REPLACE FUNCTION check_student_schedule_conflict() RETURNS trigger AS $$
        DECLARE
            clash text;
        BEGIN
            IF NEW.status NOT IN ('pending', 'enrolled') THEN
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
               AND e.status IN ('pending', 'enrolled')
             LIMIT 1;

            IF clash IS NOT NULL THEN
                RAISE EXCEPTION 'Schedule conflict: the student already has % at that time', clash;
            END IF;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        -- GRANTs for this migration
        REVOKE ALL ON FUNCTION cascade_request_status() FROM PUBLIC;
        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT EXECUTE ON FUNCTION check_request_step(), check_enrollment_row(), check_unit_limit(),
                                          check_student_schedule_conflict() TO ccc_app;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
        DROP TRIGGER IF EXISTS enrollment_requests_step_check ON enrollment_requests;
        DROP TRIGGER IF EXISTS enrollment_requests_cascade ON enrollment_requests;
        DROP TRIGGER IF EXISTS enrollments_row_check ON enrollments;
        DROP TRIGGER IF EXISTS enrollments_unit_limit_check ON enrollments;
        DROP FUNCTION IF EXISTS check_request_step();
        DROP FUNCTION IF EXISTS cascade_request_status();
        DROP FUNCTION IF EXISTS check_enrollment_row();
        DROP FUNCTION IF EXISTS check_unit_limit();

        -- Put back the per-subject active statuses in the schedule check
        CREATE OR REPLACE FUNCTION check_student_schedule_conflict() RETURNS trigger AS $$
        DECLARE
            clash text;
        BEGIN
            IF NEW.status NOT IN ('pending', 'dean_recommended', 'approved', 'enrolled') THEN
                RETURN NEW;
            END IF;
            SELECT s.code INTO clash
              FROM class_sections ns
              JOIN class_sections cs ON cs.school_year = ns.school_year AND cs.semester = ns.semester
                                    AND cs.day = ns.day AND cs.start_time < ns.end_time AND cs.end_time > ns.start_time
              JOIN enrollments e ON e.class_section_id = cs.id
              JOIN subjects s    ON s.id = cs.subject_id
             WHERE ns.id = NEW.class_section_id AND e.student_id = NEW.student_id
               AND e.id IS DISTINCT FROM NEW.id
               AND e.status IN ('pending', 'dean_recommended', 'approved', 'enrolled')
             LIMIT 1;
            IF clash IS NOT NULL THEN
                RAISE EXCEPTION 'Schedule conflict: the student already has % at that time', clash;
            END IF;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;
        SQL);
    }
};