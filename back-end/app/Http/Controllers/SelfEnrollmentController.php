<?php

namespace App\Http\Controllers;

use App\Models\Enrollment;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;

// CONTROLLER (web version): a student (2nd semester onward) requests subjects.
// The request then goes dean -> president -> registrar (see App\Support\EnrollmentFlow).
class SelfEnrollmentController extends Controller
{
    // READ: my requests with their status and remarks; ?create=1 shows the request form
    public function index(Request $request)
    {
        $student = $request->user()->student()->with('program')->firstOrFail();

        // RLS: the database only returns this student's own rows
        $requests = $student->enrollments()
            ->with(['classSection.subject', 'classSection.faculty'])
            ->orderByDesc('id')
            ->get();

        $sections = EnrollmentFlow::sectionsFor($student);

        return view('self_enrollments.index', compact('student', 'requests', 'sections'));
    }

    // CREATE: send a request (status pending)
    public function store(Request $request)
    {
        $data = $request->validate([
            'class_section_id' => ['required', 'integer'],
        ]);

        $student = $request->user()->student()->with('program')->firstOrFail();
        EnrollmentFlow::submit($student, (int) $data['class_section_id']);

        return redirect()->route('self-enrollments.index')->with('success', 'Request sent. Wait for the dean.');
    }

    // UPDATE: send a rejected request again. Route-model binding goes through RLS,
    // so another student's row gives 404.
    public function resubmit(Enrollment $enrollment)
    {
        EnrollmentFlow::resubmit($enrollment);

        return redirect()->route('self-enrollments.index')->with('success', 'Request sent again.');
    }
}