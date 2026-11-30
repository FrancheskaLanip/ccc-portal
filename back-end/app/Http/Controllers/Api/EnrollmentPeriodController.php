<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EnrollmentPeriod;
use App\Support\EnrollmentPeriods;
use Illuminate\Http\Request;

// CONTROLLER (API version): the registrar sets when each term's enrollment opens and closes.
class EnrollmentPeriodController extends Controller
{
    // READ: all periods, newest first
    public function index()
    {
        return EnrollmentPeriod::orderByDesc('opens_on')->get();
    }

    // CREATE
    public function store(Request $request)
    {
        $data = $request->validate(EnrollmentPeriods::rules());

        return response()->json(EnrollmentPeriods::save(fn () => EnrollmentPeriod::create($data)), 201);
    }

    // UPDATE
    public function update(Request $request, EnrollmentPeriod $enrollmentPeriod)
    {
        $data = $request->validate(EnrollmentPeriods::rules($enrollmentPeriod));
        EnrollmentPeriods::save(fn () => $enrollmentPeriod->update($data));

        return $enrollmentPeriod->fresh();
    }

    // DELETE (requests already sent are kept)
    public function destroy(EnrollmentPeriod $enrollmentPeriod)
    {
        $enrollmentPeriod->delete();

        return response()->noContent();
    }
}