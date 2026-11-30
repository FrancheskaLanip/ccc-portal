<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// THE APPROVAL FLOW: pending -> dean_recommended -> approved -> enrolled.
// Each role can only do its own step, in order. Laravel checks it (403), and so does PostgreSQL
// (RLS policy + trigger enrollments_step_check), even if the Laravel check is bypassed.
class ApprovalFlowTest extends TestCase
{
    // Juan requests GE103 (2nd semester) and gets back the new row
    private function juanRequests(string $code = 'GE103'): Enrollment
    {
        $juan = $this->student('CCC-2026-0001')->user;
        $id = $this->actingAs($juan)
            ->postJson('/api/self-enrollments', ['class_section_id' => $this->secondSem($code)->id])
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->json('id');

        return $this->asDb($this->user('registrar@ccc.test'), null, fn () => Enrollment::findOrFail($id));
    }

    private function decide(string $email, Enrollment $row, string $action, ?string $remarks = null)
    {
        return $this->actingAs($this->user($email))
            ->patchJson("/api/approvals/{$row->id}", ['action' => $action, 'remarks' => $remarks]);
    }

    // Run a direct SQL change as a role, inside a savepoint, and return the database error (or null)
    private function dbError(string $email, callable $write): ?string
    {
        try {
            $this->asDb($this->user($email), null, fn () => DB::transaction($write));
        } catch (QueryException $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function test_full_flow_in_order(): void
    {
        $row = $this->juanRequests();

        $this->decide('dean@ccc.test', $row, 'approve', 'Take GE103 before PA103.')
            ->assertOk()->assertJsonPath('status', 'dean_recommended');
        $this->decide('president@ccc.test', $row, 'approve')
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->decide('registrar@ccc.test', $row, 'approve')
            ->assertOk()->assertJsonPath('status', 'enrolled');

        // The trigger stamped who did each step
        $row = $row->fresh();
        $this->assertSame($this->user('dean@ccc.test')->id, $row->dean_by);
        $this->assertSame($this->user('president@ccc.test')->id, $row->president_by);
        $this->assertSame($this->user('registrar@ccc.test')->id, $row->recorded_by);
        $this->assertNotNull($row->enrolled_at);
        $this->assertSame('Take GE103 before PA103.', $row->remarks);

        // Only now does it get a grade row and appear in My Schedule
        $this->assertDatabaseHas('grades', ['enrollment_id' => $row->id]);
        $this->actingAs($this->student('CCC-2026-0001')->user)->getJson('/api/my-schedule')
            ->assertOk()->assertJsonFragment(['code' => 'GE103']);
    }

    public function test_requests_that_are_not_enrolled_are_not_official(): void
    {
        $row = $this->juanRequests();
        $this->decide('dean@ccc.test', $row, 'approve')->assertOk();
        $this->decide('president@ccc.test', $row, 'approve')->assertOk();   // approved, not yet enrolled

        // no grade row, not in My Schedule or My Grades, not in the faculty's class list
        $this->assertDatabaseMissing('grades', ['enrollment_id' => $row->id]);
        $juan = $this->student('CCC-2026-0001')->user;
        $this->actingAs($juan)->getJson('/api/my-schedule')->assertOk()->assertJsonMissing(['code' => 'GE103']);
        $this->actingAs($juan)->getJson('/api/my-grades')->assertOk()->assertJsonMissing(['code' => 'GE103']);
        $this->actingAs($this->user('faculty@ccc.test'))
            ->getJson("/api/my-classes/{$row->class_section_id}")->assertOk()->assertJsonCount(0);
    }

    public function test_no_role_can_skip_a_step(): void
    {
        $row = $this->juanRequests();   // pending

        // pending: only the dean may act
        $this->decide('president@ccc.test', $row, 'approve')->assertForbidden();
        $this->decide('registrar@ccc.test', $row, 'approve')->assertForbidden();
        $this->decide('admin@ccc.test', $row, 'approve')->assertForbidden();

        $this->decide('dean@ccc.test', $row, 'approve')->assertOk();   // dean_recommended

        // dean_recommended: the dean cannot act again, the registrar cannot jump ahead
        $this->decide('dean@ccc.test', $row, 'approve')->assertForbidden();
        $this->decide('registrar@ccc.test', $row, 'approve')->assertForbidden();

        $this->assertSame('dean_recommended', $row->fresh()->status);
    }

    public function test_registrar_cannot_skip_using_the_old_enrollments_page(): void
    {
        $row = $this->juanRequests();

        $this->actingAs($this->user('registrar@ccc.test'))
            ->putJson("/api/enrollments/{$row->id}", ['status' => 'enrolled'])
            ->assertStatus(422);

        $this->assertSame('pending', $row->fresh()->status);
    }

    public function test_student_cannot_approve_their_own_request(): void
    {
        $row = $this->juanRequests();

        $this->decide('student@ccc.test', $row, 'approve')->assertForbidden();   // role middleware
    }

    public function test_database_blocks_skipping_even_without_laravel(): void
    {
        $row = $this->juanRequests();

        // The president tries to approve a pending row directly in SQL: RLS hides it, nothing changes
        $this->asDb($this->user('president@ccc.test'), null,
            fn () => DB::update("update enrollments set status = 'approved' where id = ?", [$row->id]));
        $this->assertSame('pending', $row->fresh()->status);

        // The registrar CAN see the row (staff policy), but the trigger refuses the jump
        $error = $this->dbError('registrar@ccc.test',
            fn () => DB::update("update enrollments set status = 'enrolled' where id = ?", [$row->id]));
        $this->assertStringContainsString('Step not allowed', (string) $error);

        // The dean can see the row, but cannot jump from pending to approved (trigger)
        $error = $this->dbError('dean@ccc.test',
            fn () => DB::update("update enrollments set status = 'approved' where id = ?", [$row->id]));
        $this->assertStringContainsString('Step not allowed', (string) $error);

        $this->assertSame('pending', $row->fresh()->status);
    }

    public function test_database_blocks_a_student_from_inserting_for_someone_else(): void
    {
        $juan = $this->student('CCC-2026-0001');
        $maria = $this->student('CCC-2026-0002');

        // Maria tries to insert a row for Juan
        $error = $this->dbError('student2@ccc.test', fn () => DB::insert(
            "insert into enrollments (student_id, class_section_id, status, created_at, updated_at) values (?, ?, 'pending', now(), now())",
            [$juan->id, $this->secondSem('GE103')->id]));
        $this->assertStringContainsString('row-level security', (string) $error);

        // Maria tries to insert her own row as already enrolled (trigger: a student can only send 'pending')
        $error = $this->dbError('student2@ccc.test', fn () => DB::insert(
            "insert into enrollments (student_id, class_section_id, status, created_at, updated_at) values (?, ?, 'enrolled', now(), now())",
            [$maria->id, $this->secondSem('GE103')->id]));
        $this->assertStringContainsString('Step not allowed', (string) $error);
    }

    public function test_rejection_needs_a_remark_and_the_student_sees_it(): void
    {
        $row = $this->juanRequests();

        $this->decide('dean@ccc.test', $row, 'reject')->assertStatus(422)->assertJsonValidationErrors(['remarks']);

        $this->decide('dean@ccc.test', $row, 'reject', 'Finish PA101 first.')
            ->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame($this->user('dean@ccc.test')->id, $row->fresh()->rejected_by);

        $this->actingAs($this->student('CCC-2026-0001')->user)->getJson('/api/self-enrollments')
            ->assertOk()
            ->assertJsonPath('0.status', 'rejected')
            ->assertJsonPath('0.remarks', 'Finish PA101 first.');
    }

    public function test_each_step_can_reject(): void
    {
        // president rejects
        $row = $this->juanRequests('GE103');
        $this->decide('dean@ccc.test', $row, 'approve')->assertOk();
        $this->decide('president@ccc.test', $row, 'reject', 'No budget for this section.')
            ->assertOk()->assertJsonPath('status', 'rejected');

        // registrar rejects (missing requirements). PA103 overlaps GE103, but GE103 is rejected now,
        // and rejected rows do not block the schedule.
        $row = $this->juanRequests('PA103');
        $this->decide('dean@ccc.test', $row, 'approve')->assertOk();
        $this->decide('president@ccc.test', $row, 'approve')->assertOk();
        $this->decide('registrar@ccc.test', $row, 'reject', 'Missing Form 138.')
            ->assertOk()->assertJsonPath('status', 'rejected');
    }

    public function test_a_rejected_request_can_be_sent_again_and_starts_over(): void
    {
        $row = $this->juanRequests();
        $this->decide('dean@ccc.test', $row, 'reject', 'Wrong section.')->assertOk();

        $this->actingAs($this->student('CCC-2026-0001')->user)
            ->patchJson("/api/self-enrollments/{$row->id}/resubmit")
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('remarks', null)
            ->assertJsonPath('rejected_by', null);

        // back in the dean's queue
        $this->actingAs($this->user('dean@ccc.test'))->getJson('/api/approvals')
            ->assertOk()->assertJsonFragment(['id' => $row->id]);
    }

    public function test_each_queue_only_shows_its_own_step(): void
    {
        $row = $this->juanRequests();

        $this->actingAs($this->user('dean@ccc.test'))->getJson('/api/approvals')->assertJsonCount(1);
        $this->actingAs($this->user('president@ccc.test'))->getJson('/api/approvals')->assertJsonCount(0);
        $this->actingAs($this->user('registrar@ccc.test'))->getJson('/api/approvals')->assertJsonCount(0);

        $this->decide('dean@ccc.test', $row, 'approve')->assertOk();

        $this->actingAs($this->user('dean@ccc.test'))->getJson('/api/approvals')->assertJsonCount(0);
        $this->actingAs($this->user('president@ccc.test'))->getJson('/api/approvals')->assertJsonCount(1);
    }

    public function test_web_pages_work_for_the_whole_flow(): void
    {
        $juan = $this->student('CCC-2026-0001')->user;
        $section = $this->secondSem('GE103');

        $this->actingAs($juan)->get('/my-enrollment?create=1')->assertOk()->assertSee('GE103');
        $this->actingAs($juan)->post('/my-enrollment', ['class_section_id' => $section->id])
            ->assertRedirect('/my-enrollment');
        $row = $this->asDb($juan, null, fn () => Enrollment::where('class_section_id', $section->id)->firstOrFail());

        foreach (['dean@ccc.test' => 'dean_recommended', 'president@ccc.test' => 'approved', 'registrar@ccc.test' => 'enrolled'] as $email => $status) {
            $user = $this->user($email);
            $this->actingAs($user)->get('/approvals')->assertOk()->assertSee('CCC-2026-0001');
            $this->actingAs($user)->get("/approvals?edit={$row->id}")->assertOk();
            $this->actingAs($user)->patch("/approvals/{$row->id}", ['action' => 'approve'])
                ->assertRedirect('/approvals');
            $this->assertSame($status, $row->fresh()->status);
        }

        $this->actingAs($juan)->get('/my-schedule')->assertOk()->assertSee('GE103');
    }
}