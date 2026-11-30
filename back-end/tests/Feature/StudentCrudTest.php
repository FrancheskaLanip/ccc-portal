<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\Student;
use App\Models\User;
use Tests\TestCase;

// CRUD ENTITY 2: Students (through the JSON API used by React).
// Also shows mass-assignment protection: the role of the new account is set in code, never from the form.
class StudentCrudTest extends TestCase
{
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'program_id' => Program::where('code', 'BSPA')->value('id'),
            'student_number' => 'CCC-2026-0099',
            'first_name' => 'Pedro',
            'last_name' => 'Reyes',
            'year_level' => 1,
            'section' => 'B',
            'contact_number' => '0917 123 4567',
            'enrollment_status' => 'Not Enrolled',
            'email' => 'pedro@ccc.test',
        ];
    }

    public function test_registrar_can_create_read_update_and_delete_a_student(): void
    {
        $this->actingAs($this->user('registrar@ccc.test'));

        // CREATE (also creates the login account)
        $id = $this->postJson('/api/students', $this->payload())->assertCreated()->json('id');
        $this->assertDatabaseHas('students', ['id' => $id, 'student_number' => 'CCC-2026-0099']);
        $this->assertDatabaseHas('users', ['email' => 'pedro@ccc.test', 'role' => 'student']);

        // READ
        $this->getJson("/api/students/$id")->assertOk()->assertJsonPath('last_name', 'Reyes');

        // UPDATE
        $this->putJson("/api/students/$id", $this->payload(['last_name' => 'Ramos']))
            ->assertOk()
            ->assertJsonPath('last_name', 'Ramos');
        $this->assertDatabaseHas('users', ['email' => 'pedro@ccc.test', 'name' => 'Pedro Ramos']);

        // DELETE (deleting the account cascades to the student row)
        $this->deleteJson("/api/students/$id")->assertNoContent();
        $this->assertDatabaseMissing('students', ['id' => $id]);
        $this->assertDatabaseMissing('users', ['email' => 'pedro@ccc.test']);
    }

    public function test_validation_rejects_bad_student_number_and_duplicates(): void
    {
        $this->actingAs($this->user('registrar@ccc.test'));

        $this->postJson('/api/students', $this->payload(['student_number' => '2026-1']))
            ->assertStatus(422)->assertJsonValidationErrors(['student_number']);

        // Juan's number and email are already used
        $this->postJson('/api/students', $this->payload(['student_number' => 'CCC-2026-0001', 'email' => 'student@ccc.test']))
            ->assertStatus(422)->assertJsonValidationErrors(['student_number', 'email']);
    }

    public function test_mass_assignment_cannot_make_an_admin(): void
    {
        $this->actingAs($this->user('registrar@ccc.test'));

        // An attacker adds "role" => "admin" to the form
        $this->postJson('/api/students', $this->payload(['role' => 'admin']))->assertCreated();

        $this->assertSame('student', User::where('email', 'pedro@ccc.test')->value('role'));
    }

    public function test_a_student_cannot_list_other_students(): void
    {
        $maria = $this->student('CCC-2026-0002')->user;

        $this->actingAs($maria)->getJson('/api/students')->assertForbidden();

        // Her own record works, and it is hers
        $this->getJson('/api/my-student')->assertOk()->assertJsonPath('student_number', 'CCC-2026-0002');
    }

    public function test_rls_lets_a_student_read_only_their_own_student_row(): void
    {
        $maria = $this->student('CCC-2026-0002')->user;

        $numbers = $this->asDb($maria, null, fn () => Student::pluck('student_number')->all());

        $this->assertSame(['CCC-2026-0002'], $numbers);
    }
}