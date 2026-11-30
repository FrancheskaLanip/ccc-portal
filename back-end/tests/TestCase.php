<?php

namespace Tests;

use App\Models\ClassSection;
use App\Models\EnrollmentPeriod;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// BASE TEST CLASS for all tests.
// - The tests use the PostgreSQL database "ccc_portal_test" (see phpunit.xml and .env.testing).
// - It is migrated and seeded ONCE by the owner:  php artisan migrate:fresh --seed --database=pgsql_admin --env=testing
// - The tests connect as ccc_app (not the owner), so the RLS policies and triggers are tested for real.
// - DatabaseTransactions: every test runs inside a transaction that is rolled back at the end,
//   so the seed data is the same for every test.
abstract class TestCase extends BaseTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Safety: never run the tests on the dev or production database
        $db = DB::connection()->getDatabaseName();
        if (! str_ends_with($db, '_test')) {
            throw new RuntimeException("Tests must use a *_test database, not \"$db\".");
        }
    }

    // A seeded account, by email (example: $this->user('dean@ccc.test')). "users" has no RLS.
    protected function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    // A seeded student, by student number
    protected function student(string $number): Student
    {
        return $this->asDb(null, 'system', fn () => Student::with('user')->where('student_number', $number)->firstOrFail());
    }

    // Run some database code as if this user were logged in (same settings as the SetDatabaseUser middleware),
    // then put the previous settings back. Used to read or prepare data outside an HTTP request.
    protected function asDb(?User $user, ?string $role, callable $callback)
    {
        $before = DB::selectOne("select current_setting('app.user_id', true) as id, current_setting('app.role', true) as role");
        $set = fn ($id, $r) => DB::select("select set_config('app.user_id', ?, false), set_config('app.role', ?, false)", [$id, $r]);

        $set((string) ($user?->id ?? ''), $role ?? (string) $user?->role);
        try {
            return $callback();
        } finally {
            $set((string) ($before->id ?? ''), (string) ($before->role ?? ''));
        }
    }

    // A new class section for tests (created as the registrar, so it goes through the normal rules)
    protected function makeSection(array $overrides = []): ClassSection
    {
        $registrar = $this->user('registrar@ccc.test');
        $faculty = $this->user('faculty@ccc.test');

        return $this->asDb($registrar, null, function () use ($overrides, $faculty) {
            $subject = Subject::where('code', $overrides['subject'] ?? 'GE103')->firstOrFail();
            unset($overrides['subject']);

            return ClassSection::create($overrides + [
                'subject_id' => $subject->id,
                'faculty_id' => $faculty->id,
                'section_name' => 'T'.random_int(100, 999),
                'school_year' => '2026-2027',
                'semester' => '2nd',
                'max_students' => 40,
                'day' => 'Sat',
                'start_time' => '13:00',
                'end_time' => '14:00',
                'room' => 'T'.random_int(100, 999),
            ]);
        });
    }

    // The 2nd semester seeded section of a subject (GE103, PA103, MW102)
    protected function secondSem(string $code): ClassSection
    {
        return ClassSection::whereHas('subject', fn ($q) => $q->where('code', $code))
            ->where('semester', '2nd')->firstOrFail();
    }

    // Make enrollment for one term open today (from yesterday to next week, Philippine dates).
    // The other periods are removed first, because two periods cannot overlap.
    protected function openEnrollment(string $schoolYear = '2026-2027', string $semester = '2nd'): EnrollmentPeriod
    {
        return $this->setPeriod($schoolYear, $semester, -1, 7);
    }

    // A period that opens $from days from today and closes $to days from today
    protected function setPeriod(string $schoolYear, string $semester, int $from, int $to): EnrollmentPeriod
    {
        $today = now(EnrollmentPeriod::TIMEZONE)->startOfDay();

        return $this->asDb($this->user('registrar@ccc.test'), null, function () use ($schoolYear, $semester, $from, $to, $today) {
            EnrollmentPeriod::query()->delete();

            return EnrollmentPeriod::create([
                'school_year' => $schoolYear,
                'semester' => $semester,
                'opens_on' => $today->copy()->addDays($from)->toDateString(),
                'closes_on' => $today->copy()->addDays($to)->toDateString(),
            ]);
        });
    }

    // A student sends ONE term request through the API. Returns the JSON response.
    // $sections: section ids or 2nd-semester subject codes (e.g. ['GE103']).
    // Enrollment for the term of the first section is opened first, unless $open is false.
    protected function sendRequest(string $studentNumber, array $sections, bool $open = true)
    {
        $ids = array_map(fn ($s) => is_int($s) ? $s : $this->secondSem($s)->id, $sections);

        if ($open) {
            $first = ClassSection::find($ids[0]);
            if ($first && ! EnrollmentPeriod::isOpenFor($first->school_year, $first->semester)) {
                $this->openEnrollment($first->school_year, $first->semester);
            }
        }

        return $this->actingAs($this->student($studentNumber)->user)
            ->postJson('/api/self-enrollments', ['class_section_ids' => $ids]);
    }
}