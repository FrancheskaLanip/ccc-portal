<?php

namespace App\Http\Controllers;

use App\Models\EnrollmentRequest;
use App\Support\EnrollmentFlow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// CONTROLLER (web version): the approval queue of the dean, the president and the registrar.
// One row = one student's request for one term (all its subjects are approved or rejected together).
// Each role only sees and acts on its own step (dean: pending, president: dean_recommended,
// registrar/admin: approved).
class ApprovalController extends Controller
{
    // READ: my queue; ?edit=ID shows the decision form for one request
    public function index(Request $request)
    {
        $role = $request->user()->role;
        $queue = EnrollmentFlow::queueFor($role);

        $current = null;
        if ($request->filled('edit')) {
            $current = $queue->firstWhere('id', (int) $request->edit);
            abort_unless($current, 404);   // not in my queue
        }

        return view('approvals.index', compact('role', 'queue', 'current'));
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

        EnrollmentFlow::decide($enrollmentRequest, $request->user(), $data['action'], $data['remarks'] ?? null);

        return redirect()->route('approvals.index')
            ->with('success', $data['action'] === 'approve' ? 'Request approved.' : 'Request rejected.');
    }
}