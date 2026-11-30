<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// MODEL: one row of "enrollment_requests" = one student's enrollment for ONE TERM.
// It holds the chosen subjects (enrollments) and goes through the approval flow once:
//   pending -> dean_recommended -> approved -> enrolled   (or rejected, with a remark)
class EnrollmentRequest extends Model
{
    // Mass assignment: the approval stamps (dean_by, dean_at, ...) are NOT here.
    // The database trigger enrollment_requests_step_check fills them in, so nobody can fake them.
    protected $fillable = ['student_id', 'school_year', 'semester', 'status', 'remarks'];

    protected $casts = [
        'submitted_at' => 'datetime',
        'dean_at' => 'datetime',
        'president_at' => 'datetime',
        'recorded_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    // Extra values sent to React with every request
    protected $appends = ['term', 'status_label', 'total_units'];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    // The subjects (class sections) inside this request
    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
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

    // "2026-2027 2nd"
    public function getTermAttribute(): string
    {
        return $this->school_year.' '.$this->semester;
    }

    // "dean_recommended" -> "Dean recommended"
    public function getStatusLabelAttribute(): string
    {
        return ucfirst(str_replace('_', ' ', (string) $this->status));
    }

    // Total units of the subjects in this request (dropped subjects do not count).
    // Only computed when the subjects were loaded with ->with('enrollments.classSection.subject').
    public function getTotalUnitsAttribute(): ?int
    {
        if (! $this->relationLoaded('enrollments')) {
            return null;
        }

        return (int) $this->enrollments
            ->where('status', '!=', 'dropped')
            ->sum(fn ($e) => $e->classSection?->subject?->units ?? 0);
    }
}