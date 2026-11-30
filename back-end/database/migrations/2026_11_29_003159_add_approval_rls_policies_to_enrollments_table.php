<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// ROW-LEVEL SECURITY for the enrollment approval flow.
//   student   : INSERT only their own row, only as 'pending'; resubmit their own rejected row
//   dean      : read all requests; update only 'pending' rows, to dean_recommended or rejected
//   president : read all requests; update only 'dean_recommended' rows, to approved or rejected
//   registrar / admin : unchanged (enrollments_staff_all = everything)
//   faculty   : now sees only official rows (enrolled or dropped) of their own sections
// The trigger enrollments_step_check also checks the order, so both layers must agree.
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        -- STUDENT ---------------------------------------------------------------------
        -- (reading their own rows is the old policy enrollments_student_own)
        CREATE POLICY enrollments_student_insert ON enrollments FOR INSERT
            WITH CHECK (current_setting('app.role', true) = 'student'
                        AND student_id = app_student_id()
                        AND status = 'pending');

        CREATE POLICY enrollments_student_resubmit ON enrollments FOR UPDATE
            USING      (current_setting('app.role', true) = 'student'
                        AND student_id = app_student_id() AND status = 'rejected')
            WITH CHECK (current_setting('app.role', true) = 'student'
                        AND student_id = app_student_id() AND status = 'pending');

        -- DEAN ------------------------------------------------------------------------
        CREATE POLICY enrollments_dean_select ON enrollments FOR SELECT
            USING (current_setting('app.role', true) = 'dean');

        CREATE POLICY enrollments_dean_update ON enrollments FOR UPDATE
            USING      (current_setting('app.role', true) = 'dean' AND status = 'pending')
            WITH CHECK (current_setting('app.role', true) = 'dean' AND status IN ('dean_recommended', 'rejected'));

        -- PRESIDENT -------------------------------------------------------------------
        CREATE POLICY enrollments_president_select ON enrollments FOR SELECT
            USING (current_setting('app.role', true) = 'president');

        CREATE POLICY enrollments_president_update ON enrollments FOR UPDATE
            USING      (current_setting('app.role', true) = 'president' AND status = 'dean_recommended')
            WITH CHECK (current_setting('app.role', true) = 'president' AND status IN ('approved', 'rejected'));

        -- FACULTY: only official rows count for "My Classes" -----------------------------
        DROP POLICY IF EXISTS enrollments_faculty_select ON enrollments;
        CREATE POLICY enrollments_faculty_select ON enrollments FOR SELECT
            USING (current_setting('app.role', true) = 'faculty'
                   AND status IN ('enrolled', 'dropped')
                   AND class_section_id IN (SELECT id FROM class_sections
                                             WHERE faculty_id = NULLIF(current_setting('app.user_id', true), '')::bigint));

        -- STUDENTS table: the dean and president must see who sent the request -------------
        CREATE POLICY students_approver_select ON students FOR SELECT
            USING (current_setting('app.role', true) IN ('dean', 'president'));

        -- GRANTs for this migration
        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON enrollments TO ccc_app;
                GRANT SELECT ON students TO ccc_app;
                GRANT EXECUTE ON FUNCTION app_student_id() TO ccc_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_readonly') THEN
                GRANT SELECT ON enrollments, students TO ccc_readonly;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
        DROP POLICY IF EXISTS students_approver_select ON students;
        DROP POLICY IF EXISTS enrollments_president_update ON enrollments;
        DROP POLICY IF EXISTS enrollments_president_select ON enrollments;
        DROP POLICY IF EXISTS enrollments_dean_update ON enrollments;
        DROP POLICY IF EXISTS enrollments_dean_select ON enrollments;
        DROP POLICY IF EXISTS enrollments_student_resubmit ON enrollments;
        DROP POLICY IF EXISTS enrollments_student_insert ON enrollments;

        -- Put the old faculty policy back (without the status filter)
        DROP POLICY IF EXISTS enrollments_faculty_select ON enrollments;
        CREATE POLICY enrollments_faculty_select ON enrollments FOR SELECT
            USING (current_setting('app.role', true) = 'faculty'
                   AND class_section_id IN (SELECT id FROM class_sections
                                             WHERE faculty_id = NULLIF(current_setting('app.user_id', true), '')::bigint));
        SQL);
    }
};