<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Grade;
use Tests\TestCase;

// MY SCHEDULE and MY GRADES: two separate student pages (web + API).
class MyRecordsTest extends TestCase
{
    // Juan's seeded classes (1st sem): GE101 Mon, GE102 Mon, PA101 Tue, PA102 Thu
    public function test_schedule_lists_enrolled_classes_sorted_by_day_and_time(): void
    {
        $juan = $this->student('CCC-2026-0001')->user;

        $rows = $this->actingAs($juan)->getJson('/api/my-schedule')->assertOk()->json();

        $this->assertSame(['GE101', 'GE102', 'PA101', 'PA102'], array_column(array_column(array_column($rows, 'class_section'), 'subject'), 'code'));
        $this->assertSame(['Mon', 'Mon', 'Tue', 'Thu'], array_column(array_column($rows, 'class_section'), 'day'));
    }

    public function test_a_dropped_class_leaves_the_schedule_but_stays_in_grades(): void
    {
        $juan = $this->student('CCC-2026-0001');
        $row = $this->asDb($juan->user, null, fn () => $juan->enrollments()
            ->whereHas('classSection.subject', fn ($q) => $q->where('code', 'PA101'))->firstOrFail());

        $this->actingAs($this->user('registrar@ccc.test'))
            ->putJson("/api/enrollments/{$row->id}", ['status' => 'dropped'])->assertOk();

        $this->actingAs($juan->user)->getJson('/api/my-schedule')->assertOk()->assertJsonMissing(['code' => 'PA101']);
        $this->actingAs($juan->user)->getJson('/api/my-grades')->assertOk()
            ->assertJsonFragment(['code' => 'PA101'])
            ->assertJsonFragment(['remarks' => 'Dropped']);
    }

    public function test_grades_page_shows_grade_remarks_and_no_grade_yet(): void
    {
        $maria = $this->student('CCC-2026-0002');

        // Give Maria a grade in GE101 (as the faculty of that section)
        $faculty = $this->user('faculty@ccc.test');
        $gradeId = $this->asDb($faculty, null, fn () => Grade::whereHas('enrollment', fn ($q) => $q->where('student_id', $maria->id)
            ->whereHas('classSection.subject', fn ($s) => $s->where('code', 'GE101')))->value('id'));
        $this->actingAs($faculty)->putJson("/api/grades/$gradeId", ['grade' => 1.75])->assertOk();

        $this->actingAs($maria->user)->get('/my-grades')
            ->assertOk()
            ->assertSee('GE101')
            ->assertSee('1.75')
            ->assertSee('Passed')
            ->assertSee('No grade yet');   // MW101 has no grade
    }

    public function test_web_schedule_page_and_dashboard_links(): void
    {
        $juan = $this->student('CCC-2026-0001')->user;

        $this->actingAs($juan)->get('/my-schedule')->assertOk()->assertSee('PA102')->assertSee('Thu');
        $this->actingAs($juan)->get('/dashboard')->assertOk()
            ->assertSee('My Schedule')
            ->assertSee('My Grades')
            ->assertDontSee('PA102');   // the dashboard no longer lists subjects
    }

    public function test_only_students_can_open_these_pages(): void
    {
        foreach (['faculty@ccc.test', 'registrar@ccc.test', 'dean@ccc.test'] as $email) {
            $user = $this->user($email);
            $this->actingAs($user)->get('/my-schedule')->assertForbidden();
            $this->actingAs($user)->getJson('/api/my-grades')->assertForbidden();
        }
    }

    public function test_pending_requests_are_not_on_the_schedule(): void
    {
        $juan = $this->student('CCC-2026-0001')->user;
        $this->actingAs($juan)->postJson('/api/self-enrollments', ['class_section_id' => $this->secondSem('GE103')->id])
            ->assertCreated();

        $this->assertSame(1, $this->asDb($juan, null, fn () => Enrollment::where('status', 'pending')->count()));
        $this->actingAs($juan)->getJson('/api/my-schedule')->assertOk()->assertJsonMissing(['code' => 'GE103']);
    }
}