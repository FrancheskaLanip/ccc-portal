<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// CONTROLLER (API version): the approval queue of the dean, the president and the registrar.
class ApprovalController extends Controller
{
    // READ: the requests waiting for my step
    public function index(Request $request)
    {
        return EnrollmentFlow::queueFor($request->user()->role);
    }

    // UPDATE: approve or reject one request
    public function update(Request $request, Enrollment $enrollment)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'remarks' => ['nullable', 'string', 'max:500', 'required_if:action,reject'],
        ], [
            'remarks.required_if' => 'Write the reason for the rejection.',
        ]);

        return EnrollmentFlow::decide($enrollment, $request->user(), $data['action'], $data['remarks'] ?? null);
    }
}