<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// CONTROLLER (API version): the registrar enrolls students directly, drops or re-enrolls them.
// Requests from students go through Api\ApprovalController instead.
class EnrollmentController extends Controller
{
    // READ: all enrollments (requests included) with student, subject, section, faculty and grade
    public function index()
    {
        return Enrollment::with([
            'student:id,student_number,first_name,last_name',
            'classSection.subject:id,code,title',
            'classSection.faculty:id,name',
            'grade',
        ])->orderByDesc('id')->get();
    }

    // CREATE: enroll one student in one section (official right away)
    public function store(Request $request)
    {
        $data = $request->validate([
            'student_id' => ['required', 'exists:students,id'],
            'class_section_id' => ['required', 'exists:class_sections,id',
                Rule::unique('enrollments', 'class_section_id')->where('student_id', $request->student_id)],
        ], [
            'class_section_id.unique' => 'This student is already enrolled in that section.',
        ]);

        // Database triggers check the seats and the schedule, then create the blank grade row
        $enrollment = EnrollmentFlow::save(fn () => Enrollment::create($data + ['status' => 'enrolled']));

        return response()->json($enrollment, 201);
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
            $enrollment->grade()->update(['remarks' => $data['status'] === 'dropped' ? 'Dropped' : null]);
        });

        return $enrollment->fresh();
    }
}