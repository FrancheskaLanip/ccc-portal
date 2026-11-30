<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\Student;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// CONTROLLER (API version): the registrar enrolls a student directly in several subjects of ONE term,
// and can drop or re-enroll a subject. Requests from students go through Api\ApprovalController.
class EnrollmentController extends Controller
{
    // READ: all subject rows (requests included) with student, request, subject, faculty and grade
    public function index()
    {
        return Enrollment::with([
            'student:id,student_number,first_name,last_name',
            'request:id,status,school_year,semester',
            'classSection.subject:id,code,title,units',
            'classSection.faculty:id,name',
            'grade',
        ])->orderByDesc('id')->get();
    }

    // CREATE: enroll one student in the chosen subjects (official right away)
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
        $enrollmentRequest = EnrollmentFlow::registrarEnroll(Student::findOrFail($data['student_id']), $data['class_section_ids']);

        return response()->json($enrollmentRequest, 201);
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
            $enrollment->grade()->update(['remarks' => $data['status'] === 'dropped' ? 'Dropped' : null]);
        });

        return $enrollment->fresh();
    }
}