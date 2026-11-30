<?php

namespace App\Http\Controllers;

use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;

// CONTROLLER (web version): a student (2nd semester onward) requests the subjects of ONE term,
// up to their maximum units. The request then goes dean -> president -> registrar
// (see App\Support\EnrollmentFlow). A sent request cannot be changed.
class SelfEnrollmentController extends Controller
{
    // READ: my requests with their subjects, status and remarks.
    // ?create=1 shows the form; &term=2026-2027|2nd chooses the term to list the subjects of.
    public function index(Request $request)
    {
        $student = $request->user()->student()->with('program')->firstOrFail();

        // RLS: the database only returns this student's own requests
        $requests = EnrollmentFlow::requestsOf($student);

        // Sections grouped by term, e.g. "2026-2027|2nd" => [sections...]
        $terms = EnrollmentFlow::sectionsFor($student)
            ->groupBy(fn ($s) => $s->school_year.'|'.$s->semester);

        $term = $request->query('term', $terms->keys()->first());
        $sections = $terms->get($term, collect());

        return view('self_enrollments.index', compact('student', 'requests', 'terms', 'term', 'sections'));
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