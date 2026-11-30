<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;

// CONTROLLER (API version): a student (2nd semester onward) requests the subjects of ONE term.
// Same rules as the web version (App\Support\EnrollmentFlow).
class SelfEnrollmentController extends Controller
{
    // READ: my requests with their subjects, status and remarks (RLS returns only my own)
    public function index(Request $request)
    {
        return EnrollmentFlow::requestsOf($request->user()->student()->firstOrFail());
    }

    // READ: the class sections I may choose, and my maximum units
    public function sections(Request $request)
    {
        $student = $request->user()->student()->with('program')->firstOrFail();

        return [
            'max_units' => $student->max_units,
            'sections' => EnrollmentFlow::sectionsFor($student),
        ];
    }

    // CREATE: send ONE request with the chosen subjects (status pending)
    public function store(Request $request)
    {
        $data = $request->validate([
            'class_section_ids' => ['required', 'array', 'min:1'],
            'class_section_ids.*' => ['integer'],
        ], [
            'class_section_ids.required' => 'Choose at least one subject.',
        ]);

        $student = $request->user()->student()->with('program')->firstOrFail();

        return response()->json(EnrollmentFlow::submit($student, $data['class_section_ids']), 201);
    }
}