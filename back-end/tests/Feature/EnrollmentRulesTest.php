<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Grade;
use Tests\TestCase;

// ENROLLMENT RULES: duplicate, drop, full section, schedule conflict.
// Most rules are database triggers, so they hold for the registrar AND for student requests.
class EnrollmentRulesTest extends TestCase
{
    public function test_registrar_cannot_enroll_the_same_student_twice_in_a_section(): void
    {
        $registrar = $this->user('registrar@ccc.test');
        $juan = $this->student('CCC-2026-0001');
        $ge101 = $this->asDb($registrar, null, fn () => $juan->enrollments()->first()->class_section_id);   // Juan is already in it

        $this->actingAs($registrar)
            ->postJson('/api/enrollments', ['student_id' => $juan->id, 'class_section_id' => $ge101])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['class_section_id']);
    }

    public function test_student_cannot_request_the_same_section_twice(): void
    {
        $juan = $this->student('CCC-2026-0001')->user;
        $section = $this->secondSem('GE103')->id;

        $this->actingAs($juan)->postJson('/api/self-enrollments', ['class_section_id' => $section])->assertCreated();
        $this->actingAs($juan)->postJson('/api/self-enrollments', ['class_section_id' => $section])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['class_section_id']);
    }

    public function test_drop_marks_the_grade_dropped_and_re_enroll_clears_it(): void
    {
        $registrar = $this->user('registrar@ccc.test');
        $maria = $this->student('CCC-2026-0002');
        $row = $this->asDb($maria->user, null, fn () => $maria->enrollments()->first());

        $this->actingAs($registrar)->putJson("/api/enrollments/{$row->id}", ['status' => 'dropped'])
            ->assertOk()->assertJsonPath('status', 'dropped');
        $this->assertSame('Dropped', Grade::where('enrollment_id', $row->id)->value('remarks'));

        $this->putJson("/api/enrollments/{$row->id}", ['status' => 'enrolled'])
            ->assertOk()->assertJsonPath('status', 'enrolled');
        $this->assertNotSame('Dropped', Grade::where('enrollment_id', $row->id)->value('remarks'));
    }

    public function test_a_full_section_refuses_one_more_student(): void
    {
        $registrar = $this->user('registrar@ccc.test');
        $section = $this->makeSection(['max_students' => 1, 'semester' => '1st', 'subject' => 'GE102']);

        $this->actingAs($registrar)
            ->postJson('/api/enrollments', ['student_id' => $this->student('CCC-2026-0002')->id, 'class_section_id' => $section->id])
            ->assertCreated();

        // Seat check trigger: 1 of 1 seats taken
        $this->postJson('/api/enrollments', ['student_id' => $this->student('CCC-2026-0001')->id, 'class_section_id' => $section->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_id.0', 'This class section is already full.');
    }

    public function test_pending_requests_do_not_take_seats(): void
    {
        $section = $this->makeSection(['max_students' => 1]);

        // Juan's request is only pending, so Maria can still be enrolled directly
        $this->actingAs($this->student('CCC-2026-0001')->user)
            ->postJson('/api/self-enrollments', ['class_section_id' => $section->id])->assertCreated();

        $this->actingAs($this->user('registrar@ccc.test'))
            ->postJson('/api/enrollments', ['student_id' => $this->student('CCC-2026-0002')->id, 'class_section_id' => $section->id])
            ->assertCreated();
    }

    public function test_student_schedule_conflict_is_rejected_on_submit(): void
    {
        $juan = $this->student('CCC-2026-0001')->user;

        // GE103 = Mon 08:00-09:30 and PA103 = Mon 08:30-10:00 (2nd semester) overlap
        $this->actingAs($juan)->postJson('/api/self-enrollments', ['class_section_id' => $this->secondSem('GE103')->id])
            ->assertCreated();

        $this->actingAs($juan)->postJson('/api/self-enrollments', ['class_section_id' => $this->secondSem('PA103')->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_id.0', 'Schedule conflict: the student already has GE103 at that time.');

        $this->assertSame(1, $this->asDb($juan, null, fn () => Enrollment::where('status', 'pending')->count()));
    }

    public function test_registrar_direct_enrollment_also_checks_the_student_schedule(): void
    {
        // Juan has GE101 on Mon 08:00-09:30 (1st sem). A new 1st sem section at Mon 09:00 overlaps.
        $section = $this->makeSection(['semester' => '1st', 'subject' => 'MW101', 'day' => 'Mon',
            'start_time' => '09:00', 'end_time' => '10:00', 'faculty_id' => $this->user('faculty2@ccc.test')->id]);

        $this->actingAs($this->user('registrar@ccc.test'))
            ->postJson('/api/enrollments', ['student_id' => $this->student('CCC-2026-0001')->id, 'class_section_id' => $section->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['class_section_id']);
    }

    public function test_first_year_first_semester_is_for_the_registrar_only(): void
    {
        $section = $this->makeSection(['semester' => '1st', 'subject' => 'PE101']);

        $this->actingAs($this->student('CCC-2026-0001')->user)
            ->postJson('/api/self-enrollments', ['class_section_id' => $section->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_id.0', 'First-year, first-semester students are enrolled by the registrar.');
    }

    public function test_student_cannot_request_a_subject_outside_their_program(): void
    {
        // MW102 is a BSM subject; Juan is BSPA
        $this->actingAs($this->student('CCC-2026-0001')->user)
            ->postJson('/api/self-enrollments', ['class_section_id' => $this->secondSem('MW102')->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_id.0', 'This subject is not part of your program.');
    }
}