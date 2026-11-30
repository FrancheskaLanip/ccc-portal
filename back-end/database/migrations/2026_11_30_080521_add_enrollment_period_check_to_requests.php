<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// MIGRATION: a student's request is only accepted while enrollment for that term is open.
// The step check on enrollment_requests now calls enrollment_is_open() for a student's new request.
// The registrar's direct enrollment is not limited by the periods.
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE OR REPLACE FUNCTION check_request_step() RETURNS trigger AS $$
        DECLARE
            r   text   := COALESCE(current_setting('app.role', true), '');
            uid bigint := NULLIF(current_setting('app.user_id', true), '')::bigint;
            ok  boolean := false;
        BEGIN
            IF TG_OP = 'INSERT' THEN
                IF r = 'student' AND NEW.status = 'pending' THEN
                    -- a student may only send a request while enrollment for that term is open
                    IF NOT enrollment_is_open(NEW.school_year, NEW.semester) THEN
                        RAISE EXCEPTION 'Enrollment closed: enrollment for % % is not open', NEW.school_year, NEW.semester;
                    END IF;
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
        SQL);
    }

    public function down(): void
    {
        // The step check without the period check (same code as before)
        DB::unprepared(<<<'SQL'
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
        SQL);
    }
};