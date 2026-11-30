<?php

namespace App\Support;

use App\Models\EnrollmentPeriod;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// Shared by the web and API EnrollmentPeriodControllers (DRY): validation rules and saving.
class EnrollmentPeriods
{
    // Validation rules (the same rules are also CHECK and UNIQUE constraints in the database)
    public static function rules(?EnrollmentPeriod $current = null): array
    {
        return [
            'school_year' => ['required', 'regex:/^\d{4}-\d{4}$/'],
            'semester' => ['required', Rule::in(['1st', '2nd', 'Summer']),
                // one period per term
                Rule::unique('enrollment_periods')->where('school_year', request('school_year'))->ignore($current?->id)],
            'opens_on' => ['required', 'date'],
            'closes_on' => ['required', 'date', 'after_or_equal:opens_on'],
        ];
    }

    // Save inside a transaction (a savepoint in tests). Two periods cannot overlap: the database
    // EXCLUDE constraint refuses it, and that error becomes a friendly message.
    public static function save(callable $write)
    {
        try {
            return DB::transaction($write);
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'enrollment_periods_no_overlap')) {
                throw ValidationException::withMessages(['opens_on' => 'These dates overlap another enrollment period.']);
            }
            throw $e;
        }
    }
}