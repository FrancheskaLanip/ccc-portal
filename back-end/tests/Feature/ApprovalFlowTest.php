<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\EnrollmentRequest;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// THE APPROVAL FLOW (per term): pending -> dean_recommended -> approved -> enrolled.
// One request holds all the subjects of one term and is approved or rejected as a whole.
// Each role can only do its own step, in order. Laravel checks it (403), and so does PostgreSQL
// (RLS policies + trigger enrollment_requests_step_check), even if the Laravel check is bypassed.
class ApprovalFlowTest extends TestCase
{
    // Juan requests GE103 (+ more) for the 2nd semester and gets back the new request
    private function juanRequests(array $codes = ['GE103']): EnrollmentRequest
    {
        $id = $this->sendRequest('CCC-2026-0001', $codes)
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->json('id');

        return $this->asDb($this->user('registrar@ccc.test'), null, fn () => EnrollmentRequest::findOrFail($id));
    }

    private function decide(string $email, EnrollmentRequest $request, string $action, ?string $remarks = null)
    {
        return $this->actingAs($this->user($email))
            ->patchJson("/api/approvals/{$request->id}", ['action' => $action, 'remarks' => $remarks]);
    }

    // The status of each subject row of a request (read as the registrar)
    private function subjectStatuses(EnrollmentRequest $request): array
    {
        return $this->asDb($this->user('registrar@ccc.test'), null,
            fn () => Enrollment::where('enrollment_request_id', $request->id)->pluck('status')->unique()->values()->all());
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

    public function test_one_request_holds_several_subjects_of_one_term(): void
    {
        $request = $this->juanRequests(['GE103']);

        $this->assertSame('2026-2027', $request->school_year);
        $this->assertSame('2nd', $request->semester);
        $this->assertSame(['pending'], $this->subjectStatuses($request));

        $this->actingAs($this->student('CCC-2026-0001')->user)->getJson('/api/self-enrollments')
            ->assertOk()
            ->assertJsonPath('0.term', '2026-2027 2nd')
            ->assertJsonPath('0.total_units', 3)
            ->assertJsonCount(1, '0.enrollments');
    }

    public function test_full_flow_in_order_enrolls_all_subjects(): void
    {
        $request = $this->juanRequests();

        $this->decide('dean@ccc.test', $request, 'approve', 'Take GE103 before PA103.')
            ->assertOk()->assertJsonPath('status', 'dean_recommended');
        $this->decide('president@ccc.test', $request, 'approve')
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->decide('registrar@ccc.test', $request, 'approve')
            ->assertOk()->assertJsonPath('status', 'enrolled');

        // The trigger stamped who did each step
        $request = $request->fresh();
        $this->assertSame($this->user('dean@ccc.test')->id, $request->dean_by);
        $this->assertSame($this->user('president@ccc.test')->id, $request->president_by);
        $this->assertSame($this->user('registrar@ccc.test')->id, $request->recorded_by);
        $this->assertSame('Take GE103 before PA103.', $request->remarks);

        // The subjects followed the request: enrolled, with a grade row, in My Schedule
        $this->assertSame(['enrolled'], $this->subjectStatuses($request));
        $enrollmentId = Enrollment::where('enrollment_request_id', $request->id)->value('id');
        $this->assertDatabaseHas('grades', ['enrollment_id' => $enrollmentId]);
        $this->actingAs($this->student('CCC-2026-0001')->user)->getJson('/api/my-schedule')
            ->assertOk()->assertJsonFragment(['code' => 'GE103']);
    }

    public function test_requests_that_are_not_enrolled_are_not_official(): void
    {
        $request = $this->juanRequests();
        $this->decide('dean@ccc.test', $request, 'approve')->assertOk();
        $this->decide('president@ccc.test', $request, 'approve')->assertOk();   // approved, not yet enrolled

        $section = $this->secondSem('GE103');
        $this->assertDatabaseMissing('grades', ['enrollment_id' => Enrollment::where('enrollment_request_id', $request->id)->value('id')]);
        $juan = $this->student('CCC-2026-0001')->user;
        $this->actingAs($juan)->getJson('/api/my-schedule')->assertOk()->assertJsonMissing(['code' => 'GE103']);
        $this->actingAs($juan)->getJson('/api/my-grades')->assertOk()->assertJsonMissing(['code' => 'GE103']);
        $this->actingAs($this->user('faculty@ccc.test'))
            ->getJson("/api/my-classes/{$section->id}")->assertOk()->assertJsonCount(0);
    }

    public function test_no_role_can_skip_a_step(): void
    {
        $request = $this->juanRequests();   // pending

        $this->decide('president@ccc.test', $request, 'approve')->assertForbidden();
        $this->decide('registrar@ccc.test', $request, 'approve')->assertForbidden();
        $this->decide('admin@ccc.test', $request, 'approve')->assertForbidden();

        $this->decide('dean@ccc.test', $request, 'approve')->assertOk();   // dean_recommended

        $this->decide('dean@ccc.test', $request, 'approve')->assertForbidden();
        $this->decide('registrar@ccc.test', $request, 'approve')->assertForbidden();

        $this->assertSame('dean_recommended', $request->fresh()->status);
    }

    public function test_registrar_cannot_skip_using_the_old_enrollments_page(): void
    {
        $request = $this->juanRequests();
        $rowId = Enrollment::where('enrollment_request_id', $request->id)->value('id');

        $this->actingAs($this->user('registrar@ccc.test'))
            ->putJson("/api/enrollments/$rowId", ['status' => 'enrolled'])
            ->assertStatus(422);

        $this->assertSame(['pending'], $this->subjectStatuses($request));
    }

    public function test_student_cannot_approve_their_own_request(): void
    {
        $request = $this->juanRequests();

        $this->decide('student@ccc.test', $request, 'approve')->assertForbidden();   // role middleware
    }

    public function test_database_blocks_skipping_even_without_laravel(): void
    {
        $request = $this->juanRequests();

        // The president tries to approve a pending request in SQL: RLS hides it, nothing changes
        $this->asDb($this->user('president@ccc.test'), null,
            fn () => DB::update("update enrollment_requests set status = 'approved' where id = ?", [$request->id]));
        $this->assertSame('pending', $request->fresh()->status);

        // The registrar CAN see it (staff policy), but the trigger refuses the jump
        $error = $this->dbError('registrar@ccc.test',
            fn () => DB::update("update enrollment_requests set status = 'enrolled' where id = ?", [$request->id]));
        $this->assertStringContainsString('Step not allowed', (string) $error);

        // The registrar cannot enroll a subject row directly while its request is pending
        $error = $this->dbError('registrar@ccc.test',
            fn () => DB::update("update enrollments set status = 'enrolled' where enrollment_request_id = ?", [$request->id]));
        $this->assertStringContainsString('Step not allowed', (string) $error);

        // The dean can see it, but cannot jump from pending to approved
        $error = $this->dbError('dean@ccc.test',
            fn () => DB::update("update enrollment_requests set status = 'approved' where id = ?", [$request->id]));
        $this->assertStringContainsString('Step not allowed', (string) $error);

        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_database_blocks_a_student_from_creating_for_someone_else(): void
    {
        $this->openEnrollment('2026-2027', '2nd');   // so the date check passes and RLS is reached
        $juan = $this->student('CCC-2026-0001');

        // Maria tries to create a request for Juan (RLS WITH CHECK)
        $error = $this->dbError('student2@ccc.test', fn () => DB::insert(
            "insert into enrollment_requests (student_id, school_year, semester, status, created_at, updated_at)
             values (?, '2026-2027', '2nd', 'pending', now(), now())", [$juan->id]));
        $this->assertStringContainsString('row-level security', (string) $error);

        // Maria tries to create her own request as already enrolled (trigger)
        $maria = $this->student('CCC-2026-0002');
        $error = $this->dbError('student2@ccc.test', fn () => DB::insert(
            "insert into enrollment_requests (student_id, school_year, semester, status, created_at, updated_at)
             values (?, '2026-2027', '2nd', 'enrolled', now(), now())", [$maria->id]));
        $this->assertStringContainsString('Step not allowed', (string) $error);
    }

    public function test_a_sent_request_cannot_get_more_subjects(): void
    {
        $request = $this->juanRequests(['GE103']);
        $juan = $this->student('CCC-2026-0001');

        // Make the request look like it was sent earlier (in a past transaction)
        $this->asDb($this->user('registrar@ccc.test'), null,
            fn () => DB::update("update enrollment_requests set submitted_at = now() - interval '1 hour' where id = ?", [$request->id]));

        // Juan tries to add PA102 (BSPA) to it directly in SQL
        $pa = $this->makeSection(['subject' => 'PA101', 'semester' => '2nd', 'day' => 'Fri']);
        $error = $this->dbError('student@ccc.test', fn () => DB::insert(
            "insert into enrollments (enrollment_request_id, student_id, class_section_id, status, created_at, updated_at)
             values (?, ?, ?, 'pending', now(), now())", [$request->id, $juan->id, $pa->id]));
        $this->assertStringContainsString('Step not allowed', (string) $error);
    }

    public function test_rejection_needs_a_remark_and_rejects_every_subject(): void
    {
        $request = $this->juanRequests();

        $this->decide('dean@ccc.test', $request, 'reject')->assertStatus(422)->assertJsonValidationErrors(['remarks']);

        $this->decide('dean@ccc.test', $request, 'reject', 'Finish PA101 first.')
            ->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame($this->user('dean@ccc.test')->id, $request->fresh()->rejected_by);
        $this->assertSame(['rejected'], $this->subjectStatuses($request));

        $this->actingAs($this->student('CCC-2026-0001')->user)->getJson('/api/self-enrollments')
            ->assertOk()
            ->assertJsonPath('0.status', 'rejected')
            ->assertJsonPath('0.remarks', 'Finish PA101 first.');
    }

    public function test_each_step_can_reject(): void
    {
        // president rejects
        $request = $this->juanRequests();
        $this->decide('dean@ccc.test', $request, 'approve')->assertOk();
        $this->decide('president@ccc.test', $request, 'reject', 'No budget for this section.')
            ->assertOk()->assertJsonPath('status', 'rejected');

        // a NEW request for the same term is allowed after a rejection; the registrar rejects it
        $request = $this->juanRequests(['GE103']);
        $this->decide('dean@ccc.test', $request, 'approve')->assertOk();
        $this->decide('president@ccc.test', $request, 'approve')->assertOk();
        $this->decide('registrar@ccc.test', $request, 'reject', 'Missing Form 138.')
            ->assertOk()->assertJsonPath('status', 'rejected');
    }

    public function test_only_one_open_request_per_term(): void
    {
        $this->juanRequests(['GE103']);

        $this->sendRequest('CCC-2026-0001', ['PA103'])
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'You already have a request for 2026-2027 2nd (Pending).');
    }

    public function test_each_queue_only_shows_its_own_step(): void
    {
        $request = $this->juanRequests();

        $this->actingAs($this->user('dean@ccc.test'))->getJson('/api/approvals')->assertJsonCount(1);
        $this->actingAs($this->user('president@ccc.test'))->getJson('/api/approvals')->assertJsonCount(0);
        $this->actingAs($this->user('registrar@ccc.test'))->getJson('/api/approvals')->assertJsonCount(0);

        $this->decide('dean@ccc.test', $request, 'approve')->assertOk();

        $this->actingAs($this->user('dean@ccc.test'))->getJson('/api/approvals')->assertJsonCount(0);
        $this->actingAs($this->user('president@ccc.test'))->getJson('/api/approvals')->assertJsonCount(1);
    }

    public function test_web_pages_work_for_the_whole_flow(): void
    {
        $juan = $this->student('CCC-2026-0001')->user;
        $section = $this->secondSem('GE103');
        $this->openEnrollment('2026-2027', '2nd');

        $this->actingAs($juan)->get('/my-enrollment?create=1')->assertOk()->assertSee('GE103');
        $this->actingAs($juan)->post('/my-enrollment', ['class_section_ids' => [$section->id]])
            ->assertRedirect('/my-enrollment');
        $request = $this->asDb($juan, null, fn () => EnrollmentRequest::where('status', 'pending')->firstOrFail());

        foreach (['dean@ccc.test' => 'dean_recommended', 'president@ccc.test' => 'approved', 'registrar@ccc.test' => 'enrolled'] as $email => $status) {
            $user = $this->user($email);
            $this->actingAs($user)->get('/approvals')->assertOk()->assertSee('CCC-2026-0001');
            $this->actingAs($user)->get("/approvals?edit={$request->id}")->assertOk()->assertSee('GE103');
            $this->actingAs($user)->patch("/approvals/{$request->id}", ['action' => 'approve'])
                ->assertRedirect('/approvals');
            $this->assertSame($status, $request->fresh()->status);
        }

        $this->actingAs($juan)->get('/my-schedule')->assertOk()->assertSee('GE103');
        $this->actingAs($juan)->get('/my-enrollment')->assertOk()->assertSee('Enrolled');
    }
}