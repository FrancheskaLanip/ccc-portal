<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\EnrollmentRequest;
use App\Models\Grade;
use App\Models\Student;
use Tests\TestCase;

// ENROLLMENT RULES: duplicate, drop, full section, schedule conflict, unit limit, one term per request.
// Most rules are database triggers, so they hold for the registrar AND for student requests.
class EnrollmentRulesTest extends TestCase
{
    private function registrarEnrolls(string $studentNumber, array $sectionIds)
    {
        return $this->actingAs($this->user('registrar@ccc.test'))
            ->postJson('/api/enrollments', [
                'student_id' => $this->student($studentNumber)->id,
                'class_section_ids' => $sectionIds,
            ]);
    }

    public function test_registrar_enrolls_several_subjects_of_one_term_at_once(): void
    {
        $a = $this->makeSection(['subject' => 'GE103', 'day' => 'Fri', 'start_time' => '08:00', 'end_time' => '09:00']);
        $b = $this->makeSection(['subject' => 'PA103', 'day' => 'Fri', 'start_time' => '10:00', 'end_time' => '11:00']);

        $this->registrarEnrolls('CCC-2026-0001', [$a->id, $b->id])
            ->assertCreated()
            ->assertJsonPath('status', 'enrolled')
            ->assertJsonPath('term', '2026-2027 2nd')
            ->assertJsonCount(2, 'enrollments');

        // Both rows are official and have a grade row
        $ids = Enrollment::whereIn('class_section_id', [$a->id, $b->id])->where('status', 'enrolled')->pluck('id');
        $this->assertCount(2, $ids);
        $this->assertSame(2, Grade::whereIn('enrollment_id', $ids)->count());
    }

    public function test_registrar_cannot_enroll_the_same_student_twice_in_a_section(): void
    {
        $registrar = $this->user('registrar@ccc.test');
        $juan = $this->student('CCC-2026-0001');
        $ge101 = $this->asDb($registrar, null, fn () => $juan->enrollments()->first()->class_section_id);   // already in it

        $this->registrarEnrolls('CCC-2026-0001', [$ge101])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'This student is already enrolled in one of those sections.');
    }

    public function test_subjects_must_be_from_one_term(): void
    {
        $first = $this->makeSection(['subject' => 'GE102', 'semester' => '1st']);

        $this->registrarEnrolls('CCC-2026-0002', [$first->id, $this->secondSem('MW102')->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'Choose subjects from one term only.');
    }

    public function test_student_cannot_choose_the_same_subject_twice(): void
    {
        $other = $this->makeSection(['subject' => 'GE103', 'day' => 'Fri']);

        $this->sendRequest('CCC-2026-0001', ['GE103', $other->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'You chose two sections of the same subject.');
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
        $section = $this->makeSection(['max_students' => 1, 'subject' => 'GE103']);

        $this->registrarEnrolls('CCC-2026-0002', [$section->id])->assertCreated();

        // Seat check trigger: 1 of 1 seats taken
        $this->registrarEnrolls('CCC-2026-0001', [$section->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', "GE103-{$section->section_name} is already full.");
    }

    public function test_a_full_section_stops_the_registrar_step_of_a_request(): void
    {
        $section = $this->makeSection(['max_students' => 1, 'subject' => 'GE103']);

        // Juan requests it (pending requests do not take seats), then Maria is enrolled directly
        $id = $this->sendRequest('CCC-2026-0001', [$section->id])->assertCreated()->json('id');
        $this->registrarEnrolls('CCC-2026-0002', [$section->id])->assertCreated();

        foreach (['dean@ccc.test', 'president@ccc.test'] as $email) {
            $this->actingAs($this->user($email))->patchJson("/api/approvals/$id", ['action' => 'approve'])->assertOk();
        }

        // Recording Juan's request fails: the whole request stays 'approved'
        $this->actingAs($this->user('registrar@ccc.test'))
            ->patchJson("/api/approvals/$id", ['action' => 'approve'])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', "GE103-{$section->section_name} is already full.");
        $this->assertSame('approved', EnrollmentRequest::find($id)->status);
    }

    public function test_student_schedule_conflict_is_rejected_on_submit(): void
    {
        // GE103 = Mon 08:00-09:30 and PA103 = Mon 08:30-10:00 (2nd semester) overlap
        $this->sendRequest('CCC-2026-0001', ['GE103', 'PA103'])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'Schedule conflict: the student already has GE103 at that time.');

        // Nothing was saved: the request and its subjects are undone together
        // (Juan still has only his seeded 1st semester request)
        $juan = $this->student('CCC-2026-0001')->user;
        $this->assertSame(['1st'], $this->asDb($juan, null, fn () => EnrollmentRequest::pluck('semester')->all()));
    }

    public function test_registrar_direct_enrollment_also_checks_the_student_schedule(): void
    {
        // Juan has GE101 on Mon 08:00-09:30 (1st sem). A new 1st sem section at Mon 09:00 overlaps.
        $section = $this->makeSection(['semester' => '1st', 'subject' => 'MW101', 'day' => 'Mon',
            'start_time' => '09:00', 'end_time' => '10:00', 'faculty_id' => $this->user('faculty2@ccc.test')->id]);

        $this->registrarEnrolls('CCC-2026-0001', [$section->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['class_section_ids']);
    }

    public function test_student_cannot_go_over_the_maximum_units(): void
    {
        // Juan's maximum is lowered to 3; GE103 (3) + a PA101 section (3) = 6 units
        $juan = $this->student('CCC-2026-0001');
        $this->actingAs($this->user('registrar@ccc.test'))
            ->putJson("/api/students/{$juan->id}", $this->studentPayload($juan, ['max_units' => 3]))->assertOk();
        $pa = $this->makeSection(['subject' => 'PA101', 'day' => 'Fri']);

        $this->sendRequest('CCC-2026-0001', ['GE103', $pa->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'You chose 6 units. Your maximum is 3 units.');

        $this->sendRequest('CCC-2026-0001', ['GE103'])->assertCreated();   // 3 units is fine
    }

    public function test_the_database_also_enforces_the_unit_limit(): void
    {
        // The friendly check is skipped here: the registrar path relies on the trigger only
        $juan = $this->student('CCC-2026-0001');
        $this->actingAs($this->user('registrar@ccc.test'))
            ->putJson("/api/students/{$juan->id}", $this->studentPayload($juan, ['max_units' => 14]))->assertOk();

        // Juan already has 4 subjects in 1st sem (GE101 3 + GE102 3 + PA101 3 + PA102 3 = 12 units)
        $extra = $this->makeSection(['subject' => 'PE101', 'semester' => '1st']);   // PE101 = 2 units -> 14, ok
        $this->registrarEnrolls('CCC-2026-0001', [$extra->id])->assertCreated();

        $more = $this->makeSection(['subject' => 'MW101', 'semester' => '1st', 'day' => 'Fri']);
        $this->registrarEnrolls('CCC-2026-0001', [$more->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', fn ($m) => str_starts_with($m, 'Unit limit:'));
    }

    public function test_first_year_first_semester_is_for_the_registrar_only(): void
    {
        $section = $this->makeSection(['semester' => '1st', 'subject' => 'PE101', 'school_year' => '2027-2028']);

        $this->sendRequest('CCC-2026-0001', [$section->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'First-year, first-semester students are enrolled by the registrar.');
    }

    public function test_student_cannot_request_a_subject_outside_their_program(): void
    {
        // MW102 is a BSM subject; Juan is BSPA
        $this->sendRequest('CCC-2026-0001', ['MW102'])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'MW102 is not part of your program.');
    }

    public function test_registrar_web_form_enrolls_ticked_subjects(): void
    {
        $registrar = $this->user('registrar@ccc.test');
        $maria = $this->student('CCC-2026-0002');
        $mw102 = $this->secondSem('MW102');

        $this->actingAs($registrar)->get('/enrollments?create=1')->assertOk()->assertSee('MW102');
        $this->actingAs($registrar)->post('/enrollments', ['student_id' => $maria->id, 'class_section_ids' => [$mw102->id]])
            ->assertRedirect('/enrollments');

        $this->assertSame('enrolled', $this->asDb($registrar, null,
            fn () => Enrollment::where('student_id', $maria->id)->where('class_section_id', $mw102->id)->value('status')));

        // The student edit form shows the max units field
        $this->actingAs($registrar)->get("/students/{$maria->id}/edit")->assertOk()->assertSee('name="max_units"', false);
    }

    private function studentPayload(Student $student, array $overrides): array
    {
        $student = $this->asDb($this->user('registrar@ccc.test'), null, fn () => $student->fresh());

        return $overrides + $student->only(['program_id', 'student_number', 'first_name', 'last_name',
            'year_level', 'section', 'contact_number', 'enrollment_status']);
    }
}