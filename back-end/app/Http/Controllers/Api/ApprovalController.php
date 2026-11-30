<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EnrollmentRequest;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// CONTROLLER (API version): the approval queue of the dean, the president and the registrar.
// One row = one student's request for one term.
class ApprovalController extends Controller
{
    // READ: the requests waiting for my step
    public function index(Request $request)
    {
        return EnrollmentFlow::queueFor($request->user()->role);
    }

    // UPDATE: approve or reject one whole request
    public function update(Request $request, EnrollmentRequest $enrollmentRequest)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'remarks' => ['nullable', 'string', 'max:500', 'required_if:action,reject'],
        ], [
            'remarks.required_if' => 'Write the reason for the rejection.',
        ]);

        return EnrollmentFlow::decide($enrollmentRequest, $request->user(), $data['action'], $data['remarks'] ?? null);
    }
}