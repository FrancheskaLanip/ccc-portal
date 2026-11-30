<?php

namespace App\Support;

use App\Models\ClassSection;
use App\Models\Enrollment;
use App\Models\EnrollmentPeriod;
use App\Models\EnrollmentRequest;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// THE ENROLLMENT FLOW (per term), shared by the Blade controllers and the API controllers (DRY).
// A student chooses several subjects for ONE term, up to their maximum units (default 23),
// and only while the enrollment period of that term is open (set by the registrar).
// The whole request then goes through the approval flow once:
//   1. student submits          -> pending
//   2. dean recommends          -> dean_recommended
//   3. president approves       -> approved
//   4. registrar records it     -> enrolled (official; all its subjects become enrolled)
//   A rejection at any step     -> rejected (with a remark); the student may send a new request
// Laravel checks the rules first to give friendly messages.
// PostgreSQL checks them again (RLS + triggers), so they hold even if this code is bypassed.
class EnrollmentFlow
{
    // Which status each role works on (its queue)
    public const QUEUE = [
        'dean' => 'pending',
        'president' => 'dean_recommended',
        'registrar' => 'approved',
        'admin' => 'approved',
    ];

    // The status a request gets when that role approves it
    public const NEXT = [
        'dean' => 'dean_recommended',
        'president' => 'approved',
        'registrar' => 'enrolled',
        'admin' => 'enrolled',
    ];

    // Everything the queues and pages show about a request
    public const WITH = [
        'student.program',
        'enrollments.classSection.subject',
        'enrollments.classSection.faculty:id,name',
        'dean:id,name',
        'president:id,name',
        'recorder:id,name',
        'rejecter:id,name',
    ];

    // Class sections a student may choose: subjects of their own program, in the term whose
    // enrollment is open today, except first-year first-semester (the registrar enrolls those).
    // Nothing is open -> no sections.
    public static function sectionsFor(Student $student): Collection
    {
        $period = EnrollmentPeriod::current();
        if (! $period) {
            return collect();
        }

        $subjectIds = $student->program->subjects()->pluck('subjects.id');

        return ClassSection::with(['subject', 'faculty:id,name'])
            ->whereIn('subject_id', $subjectIds)
            ->where('school_year', $period->school_year)
            ->where('semester', $period->semester)
            ->orderBy('school_year', 'desc')
            ->orderBy('semester')
            ->get()
            ->reject(fn ($s) => self::registrarOnly($student, $s))
            ->sortBy(fn ($s) => [$s->school_year, $s->semester, $s->subject->code, $s->section_name])
            ->values();
    }

    // First year, first semester: the registrar enrolls the student
    public static function registrarOnly(Student $student, ClassSection $section): bool
    {
        return (int) $student->year_level === 1 && $section->semester === '1st';
    }

    // The student's requests, newest first (RLS: only their own)
    public static function requestsOf(Student $student): Collection
    {
        return $student->enrollmentRequests()->with(self::WITH)->orderByDesc('id')->get();
    }

    // STEP 1: the student submits ONE request with several subjects of ONE term
    public static function submit(Student $student, array $sectionIds): EnrollmentRequest
    {
        $sections = self::loadSections($sectionIds);
        $term = self::oneTerm($sections);

        // Only while the enrollment period of that term is open
        // (the database trigger enrollment_requests_step_check checks it again)
        if (! EnrollmentPeriod::isOpenFor($term['school_year'], $term['semester'])) {
            self::fail(EnrollmentPeriod::current()
                ? "Enrollment for {$term['school_year']} {$term['semester']} is not open."
                : 'Enrollment is not yet open.');
        }

        foreach ($sections as $section) {
            if (! $student->program->subjects()->whereKey($section->subject_id)->exists()) {
                self::fail("{$section->subject->code} is not part of your program.");
            }
            if (self::registrarOnly($student, $section)) {
                self::fail('First-year, first-semester students are enrolled by the registrar.');
            }
        }

        $open = $student->enrollmentRequests()
            ->where($term)->where('status', '!=', 'rejected')->first();
        if ($open) {
            self::fail("You already have a request for {$open->term} ({$open->status_label}).");
        }

        // Friendly unit check (the database trigger enrollments_unit_limit_check checks it again)
        $units = $sections->sum(fn ($s) => $s->subject->units);
        if ($units > $student->max_units) {
            self::fail("You chose {$units} units. Your maximum is {$student->max_units} units.");
        }

        // The schedule conflict is checked by the database trigger enrollments_student_schedule_check
        return self::save(function () use ($student, $sections, $term) {
            $request = EnrollmentRequest::create($term + ['student_id' => $student->id, 'status' => 'pending']);

            foreach ($sections as $section) {
                Enrollment::create([
                    'enrollment_request_id' => $request->id,
                    'student_id' => $student->id,
                    'class_section_id' => $section->id,
                    'status' => 'pending',
                ]);
            }

            return $request->fresh(self::WITH);
        });
    }

    // REGISTRAR: enroll a student directly in several subjects of one term (official right away).
    // Used for first-year first-semester students, and to add a subject to an enrolled term.
    public static function registrarEnroll(Student $student, array $sectionIds): EnrollmentRequest
    {
        $sections = self::loadSections($sectionIds);
        $term = self::oneTerm($sections);

        $request = $student->enrollmentRequests()
            ->where($term)->where('status', '!=', 'rejected')->first();
        if ($request && $request->status !== 'enrolled') {
            self::fail("This student has a request for {$request->term} that is being approved ({$request->status_label}). Use the Approvals page.");
        }

        $already = $student->enrollments()
            ->whereIn('class_section_id', $sections->pluck('id'))
            ->where('status', '!=', 'rejected')
            ->exists();
        if ($already) {
            self::fail('This student is already enrolled in one of those sections.');
        }

        // Seats, schedule and unit limit are checked by database triggers
        return self::save(function () use ($student, $sections, $term, $request) {
            $request ??= EnrollmentRequest::create($term + ['student_id' => $student->id, 'status' => 'enrolled']);

            foreach ($sections as $section) {
                Enrollment::create([
                    'enrollment_request_id' => $request->id,
                    'student_id' => $student->id,
                    'class_section_id' => $section->id,
                    'status' => 'enrolled',
                ]);
            }

            return $request->fresh(self::WITH);
        });
    }

    // The requests waiting for this role's step
    public static function queueFor(string $role): Collection
    {
        return EnrollmentRequest::with(self::WITH)
            ->where('status', self::QUEUE[$role])
            ->orderBy('submitted_at')
            ->get();
    }

    // STEPS 2 to 4: approve or reject the WHOLE request. A role can only act on its own step.
    public static function decide(EnrollmentRequest $request, User $user, string $action, ?string $remarks): EnrollmentRequest
    {
        $role = $user->role;
        abort_unless(isset(self::QUEUE[$role]), 403);
        abort_unless($request->status === self::QUEUE[$role], 403, 'This request is not at your step.');

        if ($action === 'reject' && blank($remarks)) {
            throw ValidationException::withMessages(['remarks' => 'Write the reason for the rejection.']);
        }

        return self::save(function () use ($request, $action, $role, $remarks) {
            $request->status = $action === 'approve' ? self::NEXT[$role] : 'rejected';
            if (filled($remarks)) {
                $request->remarks = $remarks;
            }
            $request->save();   // triggers stamp who/when, and the subjects follow the request

            return $request->fresh(self::WITH);
        });
    }

    // The chosen class sections (at least one, all must exist)
    private static function loadSections(array $sectionIds): Collection
    {
        $ids = collect($sectionIds)->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            self::fail('Choose at least one subject.');
        }

        $sections = ClassSection::with('subject')->whereIn('id', $ids)->get();
        if ($sections->count() !== $ids->count()) {
            self::fail('One of the chosen class sections does not exist.');
        }
        if ($sections->pluck('subject_id')->duplicates()->isNotEmpty()) {
            self::fail('You chose two sections of the same subject.');
        }

        return $sections;
    }

    // All chosen sections must be in the same term; returns ['school_year' => ..., 'semester' => ...]
    private static function oneTerm(Collection $sections): array
    {
        $terms = $sections->map(fn ($s) => $s->school_year.'|'.$s->semester)->unique();
        if ($terms->count() > 1) {
            self::fail('Choose subjects from one term only.');
        }

        return ['school_year' => $sections->first()->school_year, 'semester' => $sections->first()->semester];
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['class_section_ids' => $message]);
    }

    // Run the writes inside a transaction. If an outer transaction exists (tests), Laravel uses a
    // savepoint, so a database error only undoes these writes.
    public static function save(callable $write)
    {
        try {
            return DB::transaction($write);
        } catch (QueryException $e) {
            self::friendly($e);
        }
    }

    // Turn a database error from our triggers or policies into a message the user understands
    public static function friendly(QueryException $e): never
    {
        $msg = $e->getMessage();

        if (preg_match('/Class section (\d+) is full/', $msg, $m)) {
            $section = ClassSection::with('subject')->find($m[1]);
            $name = $section ? "{$section->subject->code}-{$section->section_name}" : 'A class section';
            self::fail("{$name} is already full.");
        }
        if (str_contains($msg, 'Enrollment closed')) {
            self::fail('Enrollment is not yet open.');
        }
        if (preg_match('/((?:Schedule conflict|Unit limit|Wrong term): [^\n(]*?)(?:\s*CONTEXT|\s*\(Connection|\n|$)/', $msg, $m)) {
            self::fail(trim($m[1]).'.');
        }
        if (str_contains($msg, 'Step not allowed') || str_contains($msg, 'row-level security')) {
            abort(403, 'You are not allowed to do this step.');
        }

        throw $e;   // anything else is a real problem: show it
    }
}