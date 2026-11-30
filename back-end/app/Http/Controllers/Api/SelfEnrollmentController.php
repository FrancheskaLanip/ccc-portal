<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;

// CONTROLLER (API version): a student (2nd semester onward) requests subjects.
// Same rules as the web version (App\Support\EnrollmentFlow).
class SelfEnrollmentController extends Controller
{
    // READ: my requests with status and remarks (RLS returns only my own rows)
    public function index(Request $request)
    {
        $student = $request->user()->student()->firstOrFail();

        return $student->enrollments()
            ->with(['classSection.subject:id,code,title,units', 'classSection.faculty:id,name'])
            ->orderByDesc('id')
            ->get();
    }

    // READ: the class sections I may choose
    public function sections(Request $request)
    {
        $student = $request->user()->student()->with('program')->firstOrFail();

        return EnrollmentFlow::sectionsFor($student);
    }

    // CREATE: send a request (status pending)
    public function store(Request $request)
    {
        $data = $request->validate([
            'class_section_id' => ['required', 'integer'],
        ]);

        $student = $request->user()->student()->with('program')->firstOrFail();

        return response()->json(EnrollmentFlow::submit($student, (int) $data['class_section_id']), 201);
    }

    // UPDATE: send a rejected request again
    public function resubmit(Enrollment $enrollment)
    {
        return EnrollmentFlow::resubmit($enrollment);
    }
}