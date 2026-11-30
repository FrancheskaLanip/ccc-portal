<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// MODEL: one row of "enrollments" (one student in one class section).
// status: pending -> dean_recommended -> approved -> enrolled, or rejected / dropped.
// Only 'enrolled' rows are official (seats, grades, My Subjects, My Classes).
class Enrollment extends Model
{
    // Mass assignment: the approval columns (dean_by, dean_at, ...) are NOT here.
    // The database trigger enrollments_step_check fills them in, so nobody can fake them.
    protected $fillable = ['student_id', 'class_section_id', 'status', 'remarks'];

    protected $casts = [
        'enrolled_at' => 'datetime',
        'submitted_at' => 'datetime',
        'dean_at' => 'datetime',
        'president_at' => 'datetime',
        'recorded_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    // Statuses that hold a place in the student's schedule
    public const ACTIVE = ['pending', 'dean_recommended', 'approved', 'enrolled'];

    // Statuses shown in My Subjects and My Classes (official rows)
    public const OFFICIAL = ['enrolled', 'dropped'];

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

    // Who did each step (users.id)
    public function dean()
    {
        return $this->belongsTo(User::class, 'dean_by');
    }

    public function president()
    {
        return $this->belongsTo(User::class, 'president_by');
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function rejecter()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    // Text for the status column, e.g. "dean_recommended" -> "Dean recommended"
    public function getStatusLabelAttribute(): string
    {
        return ucfirst(str_replace('_', ' ', $this->status));
    }
}