<?php

namespace App\Support;

use App\Models\Student;

// A STUDENT'S OWN RECORDS, shared by the Blade and API controllers (DRY).
//   schedule(): where and when my classes are   -> only 'enrolled' rows (a dropped class is not on my schedule)
//   grades():   my grades and remarks           -> 'enrolled' and 'dropped' rows (a drop shows the remark "Dropped")
// RLS: the database only returns the logged-in student's own rows.
class StudentRecords
{
    // Day order for sorting the schedule (TBA sections go last)
    private const DAY_ORDER = ['Mon' => 1, 'Tue' => 2, 'Wed' => 3, 'Thu' => 4, 'Fri' => 5, 'Sat' => 6, 'Sun' => 7];

    public static function schedule(Student $student)
    {
        return $student->enrollments()
            ->where('status', 'enrolled')
            ->with(['classSection.subject:id,code,title,units', 'classSection.faculty:id,name'])
            ->get()
            ->sortBy(fn ($e) => [
                $e->classSection->school_year,
                $e->classSection->semester,
                self::DAY_ORDER[$e->classSection->day] ?? 9,
                (string) $e->classSection->start_time,
            ])
            ->values();
    }

    public static function grades(Student $student)
    {
        return $student->enrollments()
            ->whereIn('status', ['enrolled', 'dropped'])
            ->with(['classSection.subject:id,code,title,units', 'grade'])
            ->get()
            ->sortBy(fn ($e) => [
                $e->classSection->school_year,
                $e->classSection->semester,
                $e->classSection->subject->code,
            ])
            ->values();
    }
}