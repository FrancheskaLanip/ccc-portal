<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// MIGRATION: the enrollment approval flow (2nd semester onward).
//   pending -> dean_recommended -> approved -> enrolled   (rejected can happen at any step)
// New columns record WHO did each step and WHEN. A trigger (next migration) fills them in,
// so the Laravel code cannot fake them.
// Run with the owner connection: php artisan migrate --database=pgsql_admin
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable();                                  // student sent the request
            $table->foreignId('dean_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dean_at')->nullable();
            $table->foreignId('president_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('president_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete(); // registrar
            $table->timestamp('recorded_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('remarks', 500)->nullable();                                     // dean advice or reason for rejection

            // Each approval queue lists the rows of one status, so status gets an index
            $table->index('status');
        });

        // A request is not enrolled yet, so enrolled_at must be allowed to be empty
        DB::statement('ALTER TABLE enrollments ALTER COLUMN enrolled_at DROP NOT NULL');
        DB::statement('ALTER TABLE enrollments ALTER COLUMN enrolled_at DROP DEFAULT');

        // Extend the list of allowed statuses
        DB::statement('ALTER TABLE enrollments DROP CONSTRAINT enrollments_status_check');
        DB::statement(<<<'SQL'
        ALTER TABLE enrollments ADD CONSTRAINT enrollments_status_check
            CHECK (status IN ('pending', 'dean_recommended', 'approved', 'enrolled', 'rejected', 'dropped'))
        SQL);

        // A rejected row must always say why
        DB::statement(<<<'SQL'
        ALTER TABLE enrollments ADD CONSTRAINT enrollments_rejected_remarks_check
            CHECK (status <> 'rejected' OR (remarks IS NOT NULL AND btrim(remarks) <> ''))
        SQL);

        // GRANTs for this migration (new columns are covered by the table grant)
        DB::unprepared(<<<'SQL'
        DO $$
        BEGIN
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON enrollments TO ccc_app;
                GRANT USAGE, SELECT ON SEQUENCE enrollments_id_seq TO ccc_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ccc_readonly') THEN
                GRANT SELECT ON enrollments TO ccc_readonly;
            END IF;
        END
        $$;
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE enrollments DROP CONSTRAINT IF EXISTS enrollments_rejected_remarks_check');
        DB::statement('ALTER TABLE enrollments DROP CONSTRAINT IF EXISTS enrollments_status_check');
        // Rows that only exist in the new flow cannot stay in the old table
        DB::statement("DELETE FROM enrollments WHERE status NOT IN ('enrolled', 'dropped')");
        DB::statement("ALTER TABLE enrollments ADD CONSTRAINT enrollments_status_check CHECK (status IN ('enrolled', 'dropped'))");
        DB::statement('UPDATE enrollments SET enrolled_at = COALESCE(enrolled_at, created_at, now())');
        DB::statement('ALTER TABLE enrollments ALTER COLUMN enrolled_at SET DEFAULT CURRENT_TIMESTAMP');
        DB::statement('ALTER TABLE enrollments ALTER COLUMN enrolled_at SET NOT NULL');

        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropConstrainedForeignId('dean_by');
            $table->dropConstrainedForeignId('president_by');
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropColumn(['submitted_at', 'dean_at', 'president_at', 'recorded_at', 'rejected_at', 'remarks']);
        });
    }
};