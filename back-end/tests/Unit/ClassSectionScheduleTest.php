<?php

namespace Tests\Unit;

use App\Models\ClassSection;
use App\Models\Enrollment;
use App\Models\EnrollmentRequest;
use PHPUnit\Framework\TestCase;

// UNIT TESTS: plain PHP logic, no database and no HTTP request.
class ClassSectionScheduleTest extends TestCase
{
    public function test_schedule_text_with_room(): void
    {
        $section = new ClassSection(['day' => 'Mon', 'start_time' => '08:00:00', 'end_time' => '09:30:00', 'room' => '101']);

        $this->assertSame('Mon 08:00-09:30, Room 101', $section->schedule);
    }

    public function test_schedule_is_tba_when_not_set(): void
    {
        $this->assertSame('TBA', (new ClassSection())->schedule);
    }

    public function test_status_label_and_term_are_readable(): void
    {
        $request = new EnrollmentRequest(['status' => 'dean_recommended', 'school_year' => '2026-2027', 'semester' => '2nd']);

        $this->assertSame('Dean recommended', $request->status_label);
        $this->assertSame('2026-2027 2nd', $request->term);
        $this->assertSame('Enrolled', (new Enrollment(['status' => 'enrolled']))->status_label);
    }

    // Mass assignment: the approval stamps cannot be filled from a form
    public function test_approval_columns_are_not_mass_assignable(): void
    {
        $request = new EnrollmentRequest(['status' => 'pending', 'dean_by' => 1, 'president_by' => 1, 'recorded_by' => 1]);

        $this->assertNull($request->dean_by);
        $this->assertNull($request->president_by);
        $this->assertNull($request->recorded_by);
    }
}