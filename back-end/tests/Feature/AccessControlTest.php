<?php

namespace Tests\Feature;

use App\Models\ClassSection;
use App\Models\Enrollment;
use App\Models\EnrollmentRequest;
use App\Models\Grade;
use Tests\TestCase;

// ACCESS CONTROL: role middleware (Laravel) + row-level security (PostgreSQL).
class AccessControlTest extends TestCase
{
    // PA102 is handled by faculty2. GE101 is handled by faculty (not faculty2).
    private function sectionOf(string $code): ClassSection
    {
        return ClassSection::whereHas('subject', fn ($q) => $q->where('code', $code))
            ->where('semester', '1st')->firstOrFail();
    }

    public function test_faculty2_gets_403_on_another_faculty_section_api(): void
    {
        $ge101 = $this->sectionOf('GE101');

        $this->actingAs($this->user('faculty2@ccc.test'))
            ->getJson("/api/my-classes/{$ge101->id}")
            ->assertForbidden();
    }

    public function test_faculty2_gets_403_on_another_faculty_section_web(): void
    {
        $ge101 = $this->sectionOf('GE101');

        $this->actingAs($this->user('faculty2@ccc.test'))
            ->get("/my-classes?section={$ge101->id}")
            ->assertForbidden();
    }

    public function test_faculty2_can_open_own_section(): void
    {
        $pa102 = $this->sectionOf('PA102');

        $this->actingAs($this->user('faculty2@ccc.test'))
            ->getJson("/api/my-classes/{$pa102->id}")
            ->assertOk()
            ->assertJsonCount(1);   // Juan
    }

    public function test_faculty2_cannot_see_or_change_grades_of_another_faculty(): void
    {
        $faculty2 = $this->user('faculty2@ccc.test');
        $ge101 = $this->sectionOf('GE101');

        // RLS: the grade rows of GE101 are invisible to faculty2
        $visible = $this->asDb($faculty2, null, fn () => Grade::whereHas('enrollment', fn ($q) => $q->where('class_section_id', $ge101->id))->count());
        $this->assertSame(0, $visible);

        // So the URL of such a grade is "not found" for faculty2
        $gradeId = $this->asDb($this->user('registrar@ccc.test'), null,
            fn () => Grade::whereHas('enrollment', fn ($q) => $q->where('class_section_id', $ge101->id))->value('id'));

        $this->actingAs($faculty2)->putJson("/api/grades/$gradeId", ['grade' => 1.00])->assertNotFound();
    }

    public function test_maria_cannot_see_juans_rows(): void
    {
        $maria = $this->student('CCC-2026-0002')->user;
        $juan = $this->student('CCC-2026-0001');

        // API: My Grades only has Maria's subjects (GE101 and MW101)
        $codes = collect($this->actingAs($maria)->getJson('/api/my-grades')->assertOk()->json())
            ->pluck('class_section.subject.code')->sort()->values()->all();
        $this->assertSame(['GE101', 'MW101'], $codes);

        // Database (RLS): even a query with no WHERE returns only Maria's rows
        $students = $this->asDb($maria, null, fn () => Enrollment::distinct()->pluck('student_id')->all());
        $this->assertSame([$this->student('CCC-2026-0002')->id], $students);

        $juanRows = $this->asDb($maria, null, fn () => Enrollment::where('student_id', $juan->id)->count());
        $this->assertSame(0, $juanRows);
    }

    public function test_maria_cannot_see_juans_request(): void
    {
        $maria = $this->student('CCC-2026-0002')->user;

        // Juan sends a term request
        $id = $this->sendRequest('CCC-2026-0001', ['GE103'])->assertCreated()->json('id');

        // Maria's list does not have it, and RLS hides it even with a direct query
        $ids = array_column($this->actingAs($maria)->getJson('/api/self-enrollments')->assertOk()->json(), 'id');
        $this->assertNotContains($id, $ids);
        $this->assertSame(0, $this->asDb($maria, null, fn () => EnrollmentRequest::whereKey($id)->count()));

        // Approving it as Maria: route-model binding goes through RLS first, so for her the request
        // does not exist (404). The role middleware would refuse her anyway (403).
        $this->actingAs($maria)->patchJson("/api/approvals/$id", ['action' => 'approve'])->assertNotFound();
    }

    public function test_student_cannot_open_staff_pages(): void
    {
        $juan = $this->student('CCC-2026-0001')->user;

        $this->actingAs($juan)->get('/enrollments')->assertForbidden();
        $this->actingAs($juan)->getJson('/api/approvals')->assertForbidden();
        $this->actingAs($juan)->getJson('/api/users')->assertForbidden();
    }

    public function test_dean_and_president_only_get_their_pages(): void
    {
        foreach (['dean@ccc.test', 'president@ccc.test'] as $email) {
            $user = $this->user($email);

            $this->actingAs($user)->getJson('/api/approvals')->assertOk();
            $this->actingAs($user)->getJson('/api/enrollments')->assertForbidden();
            $this->actingAs($user)->getJson('/api/students')->assertForbidden();
        }
    }

    // There is one login for everyone now. An old "portal" value is simply ignored:
    // the dean still lands on the dean dashboard (LoginGateTest tests every role).
    public function test_dean_uses_the_one_login_and_gets_the_dean_dashboard(): void
    {
        $this->postJson('/api/login', ['login' => 'dean@ccc.test', 'password' => 'password', 'portal' => 'faculty'])
            ->assertOk()
            ->assertJsonPath('role', 'dean')
            ->assertJsonPath('home', '/dean/dashboard');
    }
}