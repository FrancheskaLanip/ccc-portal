<?php

namespace App\Http\Controllers;

use App\Models\ClassSection;
use App\Models\Enrollment;
use App\Models\Student;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// CONTROLLER (web version): the registrar enrolls students directly (1st year, 1st semester),
// and can drop a student or re-enroll a dropped one.
// Requests from students (2nd semester onward) go through ApprovalController instead.
class EnrollmentController extends Controller
{
    // READ: the enrollment form + the list of all enrollments (requests included)
    public function index()
    {
        $enrollments = Enrollment::with(['student', 'classSection.subject', 'classSection.faculty', 'grade'])
            ->orderByDesc('id')
            ->get();

        $students = Student::orderBy('last_name')->get();
        $sections = ClassSection::with('subject')
            ->withCount(['enrollments as enrolled_count' => fn ($q) => $q->where('status', 'enrolled')])
            ->orderBy('school_year', 'desc')
            ->get();

        return view('enrollments.index', compact('enrollments', 'students', 'sections'));
    }

    // CREATE: enroll one student in one section (official right away)
    public function store(Request $request)
    {
        $data = $request->validate([
            'student_id' => ['required', 'exists:students,id'],
            'class_section_id' => ['required', 'exists:class_sections,id',
                // a student cannot be enrolled twice in the same section
                Rule::unique('enrollments', 'class_section_id')->where('student_id', $request->student_id)],
        ], [
            'class_section_id.unique' => 'This student is already enrolled in that section.',
        ]);

        // Database triggers check the seats and the schedule, then create the blank grade row
        EnrollmentFlow::save(fn () => Enrollment::create($data + ['status' => 'enrolled']));

        return redirect()->route('enrollments.index')->with('success', 'Student enrolled.');
    }

    // UPDATE: drop a student, or re-enroll a dropped one
    public function update(Request $request, Enrollment $enrollment)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['enrolled', 'dropped'])]]);

        if (! in_array($enrollment->status, Enrollment::OFFICIAL)) {
            throw ValidationException::withMessages(['status' => 'This is a student request. Use the Approvals page.']);
        }

        EnrollmentFlow::save(function () use ($enrollment, $data) {
            $enrollment->update(['status' => $data['status']]);

            // Dropped students get the remark "Dropped"; a re-enrolled student's remark is cleared
            // (a database trigger then works out Passed/Failed again if a grade exists)
            $enrollment->grade()->update(['remarks' => $data['status'] === 'dropped' ? 'Dropped' : null]);
        });

        return redirect()->route('enrollments.index')
            ->with('success', $data['status'] === 'dropped' ? 'Student dropped.' : 'Student re-enrolled.');
    }
}