<?php

namespace App\Http\Controllers;

use App\Models\EnrollmentPeriod;
use App\Support\EnrollmentPeriods;
use Illuminate\Http\Request;

// CONTROLLER (web version): the registrar sets when each term's enrollment opens and closes.
// One page does everything: list + add form, and the same form is used to edit (?edit=ID).
class EnrollmentPeriodController extends Controller
{
    // READ: all periods, newest first; ?create=1 = add form, ?edit=ID = edit form
    public function index(Request $request)
    {
        $periods = EnrollmentPeriod::orderByDesc('opens_on')->get();
        $editing = $request->filled('edit') ? EnrollmentPeriod::findOrFail($request->edit) : null;

        return view('enrollment_periods.index', compact('periods', 'editing'));
    }

    // CREATE
    public function store(Request $request)
    {
        $data = $request->validate(EnrollmentPeriods::rules());
        EnrollmentPeriods::save(fn () => EnrollmentPeriod::create($data));

        return redirect()->route('enrollment-periods.index')->with('success', 'Enrollment period added.');
    }

    // UPDATE
    public function update(Request $request, EnrollmentPeriod $enrollmentPeriod)
    {
        $data = $request->validate(EnrollmentPeriods::rules($enrollmentPeriod));
        EnrollmentPeriods::save(fn () => $enrollmentPeriod->update($data));

        return redirect()->route('enrollment-periods.index')->with('success', 'Enrollment period updated.');
    }

    // DELETE (requests already sent are kept)
    public function destroy(EnrollmentPeriod $enrollmentPeriod)
    {
        $enrollmentPeriod->delete();

        return redirect()->route('enrollment-periods.index')->with('success', 'Enrollment period deleted.');
    }
}