<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// MODEL: one row of "enrollments" = one subject (class section) inside an enrollment request.
// status: pending (request not finished yet), enrolled (official), rejected (request rejected), dropped.
// The approval step itself (dean, president, registrar) is on the request: see EnrollmentRequest.
// Only 'enrolled' rows are official (seats, grades, My Schedule, My Classes).
class Enrollment extends Model
{
    protected $fillable = ['enrollment_request_id', 'student_id', 'class_section_id', 'status'];

    protected $casts = [
        'enrolled_at' => 'datetime',
    ];

    // Statuses that count for the schedule and the unit limit
    public const ACTIVE = ['pending', 'enrolled'];

    // Statuses shown in My Grades and My Classes (official rows)
    public const OFFICIAL = ['enrolled', 'dropped'];

    // The term request this subject belongs to
    public function request()
    {
        return $this->belongsTo(EnrollmentRequest::class, 'enrollment_request_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function classSection()
    {
        return $this->belongsTo(ClassSection::class);
    }

    // The blank grade row is created by a database trigger when the row becomes 'enrolled'
    public function grade()
    {
        return $this->hasOne(Grade::class);
    }

    // Text for the status column, e.g. "enrolled" -> "Enrolled"
    public function getStatusLabelAttribute(): string
    {
        return ucfirst(str_replace('_', ' ', $this->status));
    }
}