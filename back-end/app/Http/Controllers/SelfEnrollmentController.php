<?php

namespace App\Http\Controllers;

use App\Models\EnrollmentPeriod;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;

// CONTROLLER (web version): a student (2nd semester onward) requests the subjects of ONE term,
// up to their maximum units, while that term's enrollment period is open.
// The request then goes dean -> president -> registrar (see App\Support\EnrollmentFlow).
// A sent request cannot be changed.
class SelfEnrollmentController extends Controller
{
    // READ: my requests with their subjects, status and remarks; ?create=1 shows the form
    public function index(Request $request)
    {
        $student = $request->user()->student()->with('program')->firstOrFail();

        // RLS: the database only returns this student's own requests
        $requests = EnrollmentFlow::requestsOf($student);

        // The term is fixed: it is the one whose enrollment is open today (or none)
        $open = EnrollmentPeriod::current();
        $next = $open ? null : EnrollmentPeriod::upcoming();
        $sections = EnrollmentFlow::sectionsFor($student);

        return view('self_enrollments.index', compact('student', 'requests', 'open', 'next', 'sections'));
    }

    // CREATE: send ONE request with the ticked subjects (status pending)
    public function store(Request $request)
    {
        $data = $request->validate([
            'class_section_ids' => ['required', 'array', 'min:1'],
            'class_section_ids.*' => ['integer'],
        ], [
            'class_section_ids.required' => 'Choose at least one subject.',
        ]);

        $student = $request->user()->student()->with('program')->firstOrFail();
        EnrollmentFlow::submit($student, $data['class_section_ids']);

        return redirect()->route('self-enrollments.index')->with('success', 'Request sent. Wait for the dean.');
    }
}