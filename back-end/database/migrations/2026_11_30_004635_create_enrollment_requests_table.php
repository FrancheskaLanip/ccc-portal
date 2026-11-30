<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// MIGRATION: enrollment is now PER TERM, not per subject.
//   enrollment_requests = one request of one student for one term (school year + semester).
//                         It goes through the approval flow ONCE:
//                         pending -> dean_recommended -> approved -> enrolled (or rejected).
//   enrollments         = the subjects (class sections) inside that request, one row each.
//                         Seats, grades, My Schedule and My Grades still use these rows.
// The approval columns (who/when/remarks) move from enrollments to enrollment_requests.
// Existing rows are copied into requests first, so no data is lost.
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('school_year', 9);                 // 2026-2027
            $table->string('semester', 10);                   // 1st, 2nd, Summer
            $table->string('status', 20)->default('pending');
            // microseconds kept (precision 6): the trigger compares it with now() to know if the
            // request was created in the current transaction
            $table->timestamp('submitted_at', 6)->nullable();
            $table->foreignId('dean_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dean_at')->nullable();
            $table->foreignId('president_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('president_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('remarks', 500)->nullable();       // dean advice or reason for rejection
            $table->timestamps();

            $table->index('status');                          // each approval queue lists one status
        });

        DB::unprepared(<<<'SQL'
        ALTER TABLE enrollment_requests ADD CONSTRAINT enrollment_requests_status_check
            CHECK (status IN ('pending', 'dean_recommended', 'approved', 'enrolled', 'rejected'));
        ALTER TABLE enrollment_requests ADD CONSTRAINT enrollment_requests_semester_check
            CHECK (semester IN ('1st', '2nd', 'Summer'));
        ALTER TABLE enrollment_requests ADD CONSTRAINT enrollment_requests_rejected_remarks_check
            CHECK (status <> 'rejected' OR (remarks IS NOT NULL AND btrim(remarks) <> ''));

        -- One open request per student per term. A rejected one stays as history,
        -- so the student can send a new request for the same term.
        CREATE UNIQUE INDEX enrollment_requests_one_per_term
            ON enrollment_requests (student_id, school_year, semester)
            WHERE status <> 'rejected';

        -- The old per-subject step trigger is replaced by triggers on enrollment_requests (next migration)
        DROP TRIGGER IF EXISTS enrollments_step_check ON enrollments;
        DROP FUNCTION IF EXISTS check_enrollment_step();

        -- Link each subject row to its request
        ALTER TABLE enrollments ADD COLUMN enrollment_request_id bigint
            REFERENCES enrollment_requests (id) ON DELETE CASCADE;

        -- COPY the existing data: one request per student per term.
        -- A term with official rows becomes an 'enrolled' request; a term with only old requests
        -- becomes 'rejected' with a remark, so the student sends a new term request.
        INSERT INTO enrollment_requests (student_id, school_year, semester, status, submitted_at,
                                         recorded_at, rejected_at, remarks, created_at, updated_at)
        SELECT e.student_id, cs.school_year, cs.semester,
               CASE WHEN bool_or(e.status IN ('enrolled', 'dropped')) THEN 'enrolled' ELSE 'rejected' END,
               min(COALESCE(e.submitted_at, e.created_at)),
               CASE WHEN bool_or(e.status IN ('enrolled', 'dropped')) THEN min(COALESCE(e.enrolled_at, e.created_at)) END,
               CASE WHEN bool_or(e.status IN ('enrolled', 'dropped')) THEN NULL ELSE now() END,
               CASE WHEN bool_or(e.status IN ('enrolled', 'dropped')) THEN NULL
                    ELSE 'Old per-subject request. Please send a new request for this term.' END,
               now(), now()
          FROM enrollments e
          JOIN class_sections cs ON cs.id = e.class_section_id
         GROUP BY e.student_id, cs.school_year, cs.semester;

        UPDATE enrollments e
           SET enrollment_request_id = r.id
          FROM class_sections cs, enrollment_requests r
         WHERE cs.id = e.class_section_id
           AND r.student_id = e.student_id
           AND r.school_year = cs.school_year
           AND r.semester = cs.semester;

        -- Old in-between statuses are not used on subject rows anymore.
        -- (Remarks now live on the request, so the old "rejected needs a remark" rule goes first.)
        ALTER TABLE enrollments DROP CONSTRAINT IF EXISTS enrollments_rejected_remarks_check;
        UPDATE enrollments SET status = 'rejected' WHERE status NOT IN ('enrolled', 'dropped');

        ALTER TABLE enrollments ALTER COLUMN enrollment_request_id SET NOT NULL;
        CREATE INDEX enrollments_enrollment_request_id_index ON enrollments (enrollment_request_id);

        -- Subject rows now only use: pending (inside a request), enrolled, rejected, dropped.
        -- The approval step lives on the request.
        ALTER TABLE enrollments DROP CONSTRAINT enrollments_status_check;
        ALTER TABLE enrollments ADD CONSTRAINT enrollments_status_check
            CHECK (status IN ('pending', 'enrolled', 'rejected', 'dropped'));

        -- A student may ask again for a section after a rejection, so the "same section once"
        -- rule now ignores rejected rows
        ALTER TABLE enrollments DROP CONSTRAINT enrollments_student_id_class_section_id_unique;
        CREATE UNIQUE INDEX enrollments_student_section_unique
            ON enrollments (student_id, class_section_id)
            WHERE status <> 'rejected';
        SQL);

        // The approval columns now live on enrollment_requests
        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dean_by');
            $table->dropConstrainedForeignId('president_by');
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropColumn(['submitted_at', 'dean_at', 'president_at', 'recorded_at', 'rejected_at', 'remarks']);
        });

        // GRANTs for this migration
        DB::unprepared(<<<'SQL'
        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON enrollment_requests, enrollments TO ccc_app;
                GRANT USAGE, SELECT ON SEQUENCE enrollment_requests_id_seq TO ccc_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_readonly') THEN
                GRANT SELECT ON enrollment_requests, enrollments TO ccc_readonly;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        // Put the approval columns back on enrollments and copy the data back from the requests
        Schema::table('enrollments', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('dean_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dean_at')->nullable();
            $table->foreignId('president_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('president_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('remarks', 500)->nullable();
        });

        DB::unprepared(<<<'SQL'
        UPDATE enrollments e
           SET submitted_at = r.submitted_at, dean_by = r.dean_by, dean_at = r.dean_at,
               president_by = r.president_by, president_at = r.president_at,
               recorded_by = r.recorded_by, recorded_at = r.recorded_at,
               rejected_by = r.rejected_by, rejected_at = r.rejected_at,
               remarks = COALESCE(r.remarks, CASE WHEN e.status = 'rejected' THEN 'Rejected' END),
               status = CASE WHEN e.status = 'pending' THEN r.status ELSE e.status END
          FROM enrollment_requests r
         WHERE r.id = e.enrollment_request_id;

        DROP INDEX IF EXISTS enrollments_student_section_unique;
        -- the old rule did not allow the same section twice, so keep only one row per section
        DELETE FROM enrollments a USING enrollments b
         WHERE a.student_id = b.student_id AND a.class_section_id = b.class_section_id AND a.id < b.id;
        ALTER TABLE enrollments ADD CONSTRAINT enrollments_student_id_class_section_id_unique
            UNIQUE (student_id, class_section_id);

        ALTER TABLE enrollments DROP CONSTRAINT enrollments_status_check;
        ALTER TABLE enrollments ADD CONSTRAINT enrollments_status_check
            CHECK (status IN ('pending', 'dean_recommended', 'approved', 'enrolled', 'rejected', 'dropped'));
        ALTER TABLE enrollments ADD CONSTRAINT enrollments_rejected_remarks_check
            CHECK (status <> 'rejected' OR (remarks IS NOT NULL AND btrim(remarks) <> ''));

        DROP INDEX IF EXISTS enrollments_enrollment_request_id_index;
        ALTER TABLE enrollments DROP COLUMN enrollment_request_id;
        DROP TABLE enrollment_requests;

        -- The old per-subject step trigger (same code as the earlier approval-flow migration)
        CREATE OR REPLACE FUNCTION check_enrollment_step() RETURNS trigger AS $$
        DECLARE
            r   text   := COALESCE(current_setting('app.role', true), '');
            uid bigint := NULLIF(current_setting('app.user_id', true), '')::bigint;
            ok  boolean := false;
        BEGIN
            IF TG_OP = 'INSERT' THEN
                IF r = 'student' AND NEW.status = 'pending' THEN ok := true;
                ELSIF r IN ('registrar', 'admin') AND NEW.status = 'enrolled' THEN ok := true; NEW.recorded_by := uid;
                ELSIF r = '' THEN ok := true;
                END IF;
                IF NOT ok THEN
                    RAISE EXCEPTION 'Step not allowed: role "%" cannot create an enrollment with status %', r, NEW.status;
                END IF;
                IF NEW.status = 'pending' THEN NEW.submitted_at := now(); NEW.enrolled_at := NULL;
                ELSIF NEW.status = 'enrolled' THEN NEW.recorded_at := now(); NEW.enrolled_at := COALESCE(NEW.enrolled_at, now());
                END IF;
                RETURN NEW;
            END IF;
            IF NEW.status = OLD.status THEN RETURN NEW; END IF;
            IF r = '' THEN ok := true;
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
                ok := true;  NEW.submitted_at := now();
                NEW.dean_by := NULL; NEW.dean_at := NULL; NEW.president_by := NULL; NEW.president_at := NULL;
                NEW.rejected_by := NULL; NEW.rejected_at := NULL; NEW.remarks := NULL;
            ELSIF OLD.status = 'enrolled' AND NEW.status = 'dropped' AND r IN ('registrar', 'admin') THEN ok := true;
            ELSIF OLD.status = 'dropped' AND NEW.status = 'enrolled' AND r IN ('registrar', 'admin') THEN ok := true;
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

        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT EXECUTE ON FUNCTION check_enrollment_step() TO ccc_app;
            END IF;
        END
        $$;
        SQL);
    }
};