<?php

namespace App\Support;

use App\Models\ClassSection;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// THE ENROLLMENT APPROVAL FLOW, shared by the Blade controllers and the API controllers (DRY).
//   1. student submits          -> pending
//   2. dean recommends          -> dean_recommended
//   3. president approves       -> approved
//   4. registrar records it     -> enrolled (official)
//   A rejection at any step     -> rejected (with a remark)
// Laravel checks the rules first to give friendly messages.
// PostgreSQL checks them again (RLS + trigger enrollments_step_check), so they hold even if this code is bypassed.
class EnrollmentFlow
{
    // Which status each role works on (its queue)
    public const QUEUE = [
        'dean' => 'pending',
        'president' => 'dean_recommended',
        'registrar' => 'approved',
        'admin' => 'approved',
    ];

    // The status a row gets when that role approves it
    public const NEXT = [
        'dean' => 'dean_recommended',
        'president' => 'approved',
        'registrar' => 'enrolled',
        'admin' => 'enrolled',
    ];

    // Class sections a student may choose: subjects of their own program
    public static function sectionsFor(Student $student)
    {
        $subjectIds = $student->program->subjects()->pluck('subjects.id');

        return ClassSection::with(['subject', 'faculty:id,name'])
            ->whereIn('subject_id', $subjectIds)
            ->orderBy('school_year', 'desc')
            ->orderBy('semester')
            ->get()
            // first-year, first-semester sections are enrolled by the registrar only
            ->reject(fn ($s) => self::registrarOnly($student, $s))
            ->values();
    }

    // First year, first semester: the registrar enrolls the student (old flow)
    public static function registrarOnly(Student $student, ClassSection $section): bool
    {
        return (int) $student->year_level === 1 && $section->semester === '1st';
    }

    // STEP 1: the student submits a request for one class section
    public static function submit(Student $student, int $sectionId): Enrollment
    {
        $section = ClassSection::find($sectionId);
        $fail = fn ($msg) => throw ValidationException::withMessages(['class_section_id' => $msg]);

        if (! $section) {
            $fail('That class section does not exist.');
        }
        if (! $student->program->subjects()->whereKey($section->subject_id)->exists()) {
            $fail('This subject is not part of your program.');
        }
        if (self::registrarOnly($student, $section)) {
            $fail('First-year, first-semester students are enrolled by the registrar.');
        }

        // RLS: a student only sees their own rows, so these checks only look at their own requests
        $existing = $student->enrollments()->where('class_section_id', $section->id)->first();
        if ($existing) {
            $fail($existing->status === 'rejected'
                ? 'This request was rejected. Use "Resubmit" on your list instead.'
                : 'You already have a request for this class section.');
        }

        $sameSubject = $student->enrollments()
            ->whereIn('status', Enrollment::ACTIVE)
            ->whereHas('classSection', fn ($q) => $q->where('subject_id', $section->subject_id)
                ->where('school_year', $section->school_year)
                ->where('semester', $section->semester))
            ->exists();
        if ($sameSubject) {
            $fail('You already have a request for this subject in this term.');
        }

        // The schedule conflict is checked by the database trigger enrollments_student_schedule_check
        return self::save(fn () => Enrollment::create([
            'student_id' => $student->id,
            'class_section_id' => $section->id,
            'status' => 'pending',
        ]));
    }

    // The student sends a rejected request again (back to pending)
    public static function resubmit(Enrollment $enrollment): Enrollment
    {
        if ($enrollment->status !== 'rejected') {
            throw ValidationException::withMessages(['status' => 'Only a rejected request can be sent again.']);
        }

        return self::save(function () use ($enrollment) {
            $enrollment->update(['status' => 'pending']);   // the trigger clears the old approvals

            return $enrollment->fresh();
        });
    }

    // The requests waiting for this role's step
    public static function queueFor(string $role)
    {
        return Enrollment::with([
            'student.program',
            'classSection.subject',
            'classSection.faculty:id,name',
            'dean:id,name',
            'president:id,name',
        ])
            ->where('status', self::QUEUE[$role])
            ->orderBy('submitted_at')
            ->get();
    }

    // STEPS 2 to 4: approve or reject. A role can only act on its own step.
    public static function decide(Enrollment $enrollment, User $user, string $action, ?string $remarks): Enrollment
    {
        $role = $user->role;
        abort_unless(isset(self::QUEUE[$role]), 403);
        abort_unless($enrollment->status === self::QUEUE[$role], 403, 'This request is not at your step.');

        if ($action === 'reject' && blank($remarks)) {
            throw ValidationException::withMessages(['remarks' => 'Write the reason for the rejection.']);
        }

        return self::save(function () use ($enrollment, $action, $role, $remarks) {
            $enrollment->status = $action === 'approve' ? self::NEXT[$role] : 'rejected';
            if (filled($remarks)) {
                $enrollment->remarks = $remarks;
            }
            $enrollment->save();   // the trigger stamps who and when

            return $enrollment->fresh();
        });
    }

    // Run one write inside a transaction. If an outer transaction exists (tests), Laravel uses a
    // savepoint, so a database error only undoes this write.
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

        if (str_contains($msg, 'is full')) {
            throw ValidationException::withMessages(['class_section_id' => 'This class section is already full.']);
        }
        if (preg_match('/(Schedule conflict: [^\n(]*?)(?:\s*CONTEXT|\s*\(Connection|\n|$)/', $msg, $m)) {
            throw ValidationException::withMessages(['class_section_id' => trim($m[1]).'.']);
        }
        if (str_contains($msg, 'Step not allowed') || str_contains($msg, 'row-level security')) {
            abort(403, 'You are not allowed to do this step.');
        }

        throw $e;   // anything else is a real problem: show it
    }
}