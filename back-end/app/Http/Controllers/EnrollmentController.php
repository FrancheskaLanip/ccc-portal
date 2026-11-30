<?php

namespace App\Http\Controllers;

use App\Models\ClassSection;
use App\Models\Enrollment;
use App\Models\Student;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// CONTROLLER (web version): the registrar enrolls a student directly in several subjects of ONE term
// (1st year, 1st semester, or adding a subject to an enrolled term), and can drop or re-enroll a subject.
// Requests from students (2nd semester onward) go through ApprovalController instead.
class EnrollmentController extends Controller
{
    // READ: the enrollment form + the list of all subject rows (requests included)
    public function index()
    {
        $enrollments = Enrollment::with(['student', 'request', 'classSection.subject', 'classSection.faculty', 'grade'])
            ->orderByDesc('id')
            ->get();

        $students = Student::orderBy('last_name')->get();
        $sections = ClassSection::with('subject')
            ->withCount(['enrollments as enrolled_count' => fn ($q) => $q->where('status', 'enrolled')])
            ->orderBy('school_year', 'desc')
            ->orderBy('semester')
            ->get();

        return view('enrollments.index', compact('enrollments', 'students', 'sections'));
    }

    // CREATE: enroll one student in the ticked subjects (official right away)
    public function store(Request $request)
    {
        $data = $request->validate([
            'student_id' => ['required', 'exists:students,id'],
            'class_section_ids' => ['required', 'array', 'min:1'],
            'class_section_ids.*' => ['integer', 'exists:class_sections,id'],
        ], [
            'class_section_ids.required' => 'Choose at least one subject.',
        ]);

        // Database triggers check the seats, the schedule and the unit limit, then create the grade rows
        EnrollmentFlow::registrarEnroll(Student::findOrFail($data['student_id']), $data['class_section_ids']);

        return redirect()->route('enrollments.index')->with('success', 'Student enrolled.');
    }

    // UPDATE: drop a subject, or re-enroll a dropped one
    public function update(Request $request, Enrollment $enrollment)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['enrolled', 'dropped'])]]);

        if (! in_array($enrollment->status, Enrollment::OFFICIAL)) {
            throw ValidationException::withMessages(['status' => 'This subject is part of a request. Use the Approvals page.']);
        }

        EnrollmentFlow::save(function () use ($enrollment, $data) {
            $enrollment->update(['status' => $data['status']]);

            // Dropped students get the remark "Dropped"; a re-enrolled student's remark is cleared
            // (a database trigger then works out Passed/Failed again if a grade exists)
            $enrollment->grade()->update(['remarks' => $data['status'] === 'dropped' ? 'Dropped' : null]);
        });

        return redirect()->route('enrollments.index')
            ->with('success', $data['status'] === 'dropped' ? 'Subject dropped.' : 'Subject re-enrolled.');
    }
}