<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// MODEL: one row of "enrollment_periods" = the days a term's enrollment is open (both days included).
// Students can only send a request while the period of that term is open.
// Dates are checked in Philippine time (the database function enrollment_is_open() does the same).
class EnrollmentPeriod extends Model
{
    public const TIMEZONE = 'Asia/Manila';

    protected $fillable = ['school_year', 'semester', 'opens_on', 'closes_on'];

    protected $casts = [
        'opens_on' => 'date',
        'closes_on' => 'date',
    ];

    // Extra values sent to React
    protected $appends = ['term', 'state'];

    // Today's date in the Philippines, e.g. "2026-12-20"
    public static function today(): string
    {
        return now(self::TIMEZONE)->toDateString();
    }

    // The period that is open today (there is at most one: periods cannot overlap)
    public static function current(): ?self
    {
        $today = self::today();

        return self::whereDate('opens_on', '<=', $today)->whereDate('closes_on', '>=', $today)->first();
    }

    // The next period that has not opened yet
    public static function upcoming(): ?self
    {
        return self::whereDate('opens_on', '>', self::today())->orderBy('opens_on')->first();
    }

    // Is enrollment for this term open today?
    public static function isOpenFor(string $schoolYear, string $semester): bool
    {
        $period = self::current();

        return $period && $period->school_year === $schoolYear && $period->semester === $semester;
    }

    // "2026-2027 2nd"
    public function getTermAttribute(): string
    {
        return $this->school_year.' '.$this->semester;
    }

    // Open, Upcoming or Closed (for the registrar's list)
    public function getStateAttribute(): string
    {
        $today = self::today();

        return match (true) {
            $this->opens_on->toDateString() > $today => 'Upcoming',
            $this->closes_on->toDateString() < $today => 'Closed',
            default => 'Open',
        };
    }
}