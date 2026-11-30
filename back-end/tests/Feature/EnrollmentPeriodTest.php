<?php

namespace Tests\Feature;

use App\Models\EnrollmentPeriod;
use App\Models\EnrollmentRequest;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// ENROLLMENT PERIODS: students can only enroll between the dates the registrar sets.
// Outside them they see "Enrollment is not yet open." The term is not chosen: it is the open one.
class EnrollmentPeriodTest extends TestCase
{
    public function test_student_sees_not_yet_open_with_the_opening_date(): void
    {
        $period = $this->setPeriod('2026-2027', '2nd', 10, 20);   // opens in 10 days
        $juan = $this->student('CCC-2026-0001')->user;
        $date = $period->opens_on->format('F j, Y');

        $this->actingAs($juan)->get('/my-enrollment')->assertOk()
            ->assertSee('Enrollment is not yet open.')
            ->assertSee("opens on $date")
            ->assertDontSee('+ Enroll for');
        $this->actingAs($juan)->get('/my-enrollment?create=1')->assertOk()
            ->assertSee('Enrollment is not yet open.')
            ->assertDontSee('Send request');

        $this->actingAs($juan)->getJson('/api/self-enrollments/sections')->assertOk()
            ->assertJsonPath('open_period', null)
            ->assertJsonPath('next_period.term', '2026-2027 2nd')
            ->assertJsonCount(0, 'sections');
    }

    public function test_no_period_at_all_shows_not_yet_open(): void
    {
        $this->asDb($this->user('registrar@ccc.test'), null, fn () => EnrollmentPeriod::query()->delete());

        $this->actingAs($this->student('CCC-2026-0001')->user)->get('/my-enrollment')->assertOk()
            ->assertSee('Enrollment is not yet open.');
    }

    public function test_sending_a_request_while_closed_is_refused(): void
    {
        $this->setPeriod('2026-2027', '2nd', 10, 20);

        $this->sendRequest('CCC-2026-0001', ['GE103'], open: false)
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'Enrollment is not yet open.');
    }

    public function test_a_closed_period_also_refuses(): void
    {
        $this->setPeriod('2026-2027', '2nd', -20, -1);   // ended yesterday

        $this->sendRequest('CCC-2026-0001', ['GE103'], open: false)->assertStatus(422);
    }

    public function test_when_open_the_term_is_fixed_to_the_open_one(): void
    {
        $this->openEnrollment('2026-2027', '2nd');
        $juan = $this->student('CCC-2026-0001')->user;

        $sections = $this->actingAs($juan)->getJson('/api/self-enrollments/sections')->assertOk()
            ->assertJsonPath('open_period.term', '2026-2027 2nd')
            ->json('sections');

        // Only 2nd semester sections of Juan's program (GE103, PA103)
        $this->assertEqualsCanonicalizing(['2nd'], array_unique(array_column($sections, 'semester')));
        $this->assertEqualsCanonicalizing(['GE103', 'PA103'], array_column(array_column($sections, 'subject'), 'code'));

        $this->actingAs($juan)->get('/my-enrollment')->assertOk()->assertSee('+ Enroll for 2026-2027 2nd');
        $this->sendRequest('CCC-2026-0001', ['GE103'])->assertCreated();
    }

    public function test_a_section_of_another_term_is_refused_while_one_term_is_open(): void
    {
        $this->openEnrollment('2026-2027', '2nd');
        $other = $this->makeSection(['subject' => 'GE103', 'school_year' => '2027-2028', 'semester' => '2nd']);

        $this->sendRequest('CCC-2026-0001', [$other->id], open: false)
            ->assertStatus(422)
            ->assertJsonPath('errors.class_section_ids.0', 'Enrollment for 2027-2028 2nd is not open.');
    }

    public function test_the_database_refuses_a_request_outside_the_period(): void
    {
        $this->setPeriod('2026-2027', '2nd', 10, 20);
        $juan = $this->student('CCC-2026-0001');

        try {
            $this->asDb($juan->user, null, fn () => DB::transaction(fn () => DB::insert(
                "insert into enrollment_requests (student_id, school_year, semester, status, created_at, updated_at)
                 values (?, '2026-2027', '2nd', 'pending', now(), now())", [$juan->id])));
            $this->fail('The database accepted a request while enrollment was closed.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Enrollment closed', $e->getMessage());
        }
    }

    public function test_the_registrar_can_still_enroll_directly_while_closed(): void
    {
        $this->setPeriod('2026-2027', '2nd', 10, 20);

        $this->actingAs($this->user('registrar@ccc.test'))
            ->postJson('/api/enrollments', [
                'student_id' => $this->student('CCC-2026-0002')->id,
                'class_section_ids' => [$this->secondSem('MW102')->id],
            ])
            ->assertCreated();
    }

    public function test_registrar_manages_periods(): void
    {
        $this->actingAs($this->user('registrar@ccc.test'));
        $this->asDb($this->user('registrar@ccc.test'), null, fn () => EnrollmentPeriod::query()->delete());

        // CREATE
        $id = $this->postJson('/api/enrollment-periods', [
            'school_year' => '2027-2028', 'semester' => '1st', 'opens_on' => '2027-06-01', 'closes_on' => '2027-06-15',
        ])->assertCreated()->assertJsonPath('term', '2027-2028 1st')->json('id');

        // UPDATE
        $this->putJson("/api/enrollment-periods/$id", [
            'school_year' => '2027-2028', 'semester' => '1st', 'opens_on' => '2027-06-01', 'closes_on' => '2027-06-20',
        ])->assertOk();
        $this->assertSame('2027-06-20', EnrollmentPeriod::find($id)->closes_on->toDateString());

        // closes before it opens
        $this->postJson('/api/enrollment-periods', [
            'school_year' => '2027-2028', 'semester' => '2nd', 'opens_on' => '2027-11-10', 'closes_on' => '2027-11-01',
        ])->assertStatus(422)->assertJsonValidationErrors(['closes_on']);

        // overlaps the first one (EXCLUDE constraint in the database)
        $this->postJson('/api/enrollment-periods', [
            'school_year' => '2027-2028', 'semester' => 'Summer', 'opens_on' => '2027-06-10', 'closes_on' => '2027-06-25',
        ])->assertStatus(422)->assertJsonPath('errors.opens_on.0', 'These dates overlap another enrollment period.');

        // same term twice
        $this->postJson('/api/enrollment-periods', [
            'school_year' => '2027-2028', 'semester' => '1st', 'opens_on' => '2027-07-01', 'closes_on' => '2027-07-05',
        ])->assertStatus(422)->assertJsonValidationErrors(['semester']);

        // DELETE
        $this->deleteJson("/api/enrollment-periods/$id")->assertNoContent();
        $this->assertDatabaseMissing('enrollment_periods', ['id' => $id]);
    }

    public function test_web_page_for_the_registrar_and_only_staff_can_manage(): void
    {
        $this->actingAs($this->user('registrar@ccc.test'))->get('/enrollment-periods')->assertOk()
            ->assertSee('2026-2027 2nd')->assertSee('Dec 20, 2026');
        $this->actingAs($this->user('registrar@ccc.test'))->get('/enrollment-periods?create=1')->assertOk();

        $juan = $this->student('CCC-2026-0001')->user;
        $this->actingAs($juan)->get('/enrollment-periods')->assertForbidden();
        $this->actingAs($juan)->postJson('/api/enrollment-periods', [])->assertForbidden();
        $this->actingAs($this->user('dean@ccc.test'))->getJson('/api/enrollment-periods')->assertForbidden();
    }

    public function test_requests_already_sent_are_kept_after_enrollment_closes(): void
    {
        $id = $this->sendRequest('CCC-2026-0001', ['GE103'])->assertCreated()->json('id');
        $this->setPeriod('2026-2027', '2nd', -20, -1);   // now closed

        // the approval flow continues
        $this->actingAs($this->user('dean@ccc.test'))->patchJson("/api/approvals/$id", ['action' => 'approve'])->assertOk();
        $this->assertSame('dean_recommended', EnrollmentRequest::find($id)->status);
    }
}