<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// ROW-LEVEL SECURITY for per-term enrollment requests.
//   student   : read and create only their own requests, only as 'pending'
//   dean      : read all; update only 'pending' requests, to dean_recommended or rejected
//   president : read all; update only 'dean_recommended' requests, to approved or rejected
//   registrar / admin : everything
//   ccc_readonly : read only
// On enrollments (the subjects), the old per-subject approval policies are removed:
// the dean and president no longer change subject rows; the cascade trigger does it.
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        ALTER TABLE enrollment_requests ENABLE ROW LEVEL SECURITY;

        -- STUDENT
        CREATE POLICY requests_student_own ON enrollment_requests FOR SELECT
            USING (current_setting('app.role', true) = 'student' AND student_id = app_student_id());

        CREATE POLICY requests_student_insert ON enrollment_requests FOR INSERT
            WITH CHECK (current_setting('app.role', true) = 'student'
                        AND student_id = app_student_id()
                        AND status = 'pending');

        -- DEAN
        CREATE POLICY requests_dean_select ON enrollment_requests FOR SELECT
            USING (current_setting('app.role', true) = 'dean');

        CREATE POLICY requests_dean_update ON enrollment_requests FOR UPDATE
            USING      (current_setting('app.role', true) = 'dean' AND status = 'pending')
            WITH CHECK (current_setting('app.role', true) = 'dean' AND status IN ('dean_recommended', 'rejected'));

        -- PRESIDENT
        CREATE POLICY requests_president_select ON enrollment_requests FOR SELECT
            USING (current_setting('app.role', true) = 'president');

        CREATE POLICY requests_president_update ON enrollment_requests FOR UPDATE
            USING      (current_setting('app.role', true) = 'president' AND status = 'dean_recommended')
            WITH CHECK (current_setting('app.role', true) = 'president' AND status IN ('approved', 'rejected'));

        -- REGISTRAR and ADMIN
        CREATE POLICY requests_staff_all ON enrollment_requests FOR ALL
            USING      (current_setting('app.role', true) IN ('admin', 'registrar'))
            WITH CHECK (current_setting('app.role', true) IN ('admin', 'registrar'));

        -- Subject rows: no more per-subject approval or resubmit
        DROP POLICY IF EXISTS enrollments_student_resubmit ON enrollments;
        DROP POLICY IF EXISTS enrollments_dean_update ON enrollments;
        DROP POLICY IF EXISTS enrollments_president_update ON enrollments;

        -- READONLY role and GRANTs for this migration
        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_readonly') THEN
                CREATE POLICY requests_readonly_select ON enrollment_requests FOR SELECT TO ccc_readonly USING (true);
                GRANT SELECT ON enrollment_requests TO ccc_readonly;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON enrollment_requests TO ccc_app;
                GRANT USAGE, SELECT ON SEQUENCE enrollment_requests_id_seq TO ccc_app;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
        DROP POLICY IF EXISTS requests_readonly_select ON enrollment_requests;
        DROP POLICY IF EXISTS requests_staff_all ON enrollment_requests;
        DROP POLICY IF EXISTS requests_president_update ON enrollment_requests;
        DROP POLICY IF EXISTS requests_president_select ON enrollment_requests;
        DROP POLICY IF EXISTS requests_dean_update ON enrollment_requests;
        DROP POLICY IF EXISTS requests_dean_select ON enrollment_requests;
        DROP POLICY IF EXISTS requests_student_insert ON enrollment_requests;
        DROP POLICY IF EXISTS requests_student_own ON enrollment_requests;
        ALTER TABLE enrollment_requests DISABLE ROW LEVEL SECURITY;

        -- Put the per-subject policies back
        CREATE POLICY enrollments_student_resubmit ON enrollments FOR UPDATE
            USING      (current_setting('app.role', true) = 'student'
                        AND student_id = app_student_id() AND status = 'rejected')
            WITH CHECK (current_setting('app.role', true) = 'student'
                        AND student_id = app_student_id() AND status = 'pending');
        CREATE POLICY enrollments_dean_update ON enrollments FOR UPDATE
            USING      (current_setting('app.role', true) = 'dean' AND status = 'pending')
            WITH CHECK (current_setting('app.role', true) = 'dean' AND status IN ('dean_recommended', 'rejected'));
        CREATE POLICY enrollments_president_update ON enrollments FOR UPDATE
            USING      (current_setting('app.role', true) = 'president' AND status = 'dean_recommended')
            WITH CHECK (current_setting('app.role', true) = 'president' AND status IN ('approved', 'rejected'));
        SQL);
    }
};