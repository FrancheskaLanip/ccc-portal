<?php

namespace Tests\Feature;

use App\Models\Program;
use Tests\TestCase;

// CRUD ENTITY 1: Programs (through the JSON API used by React).
// Covers create, read, update, delete, validation and role protection.
class ProgramCrudTest extends TestCase
{
    public function test_registrar_can_create_read_update_and_delete_a_program(): void
    {
        $registrar = $this->user('registrar@ccc.test');

        // CREATE
        $id = $this->actingAs($registrar)
            ->postJson('/api/programs', ['code' => 'BSIT', 'name' => 'Bachelor of Science in Information Technology'])
            ->assertCreated()
            ->json('id');

        // READ (list and one)
        $this->getJson('/api/programs')->assertOk()->assertJsonFragment(['code' => 'BSIT']);
        $this->getJson("/api/programs/$id")->assertOk()->assertJsonPath('code', 'BSIT');

        // UPDATE
        $this->putJson("/api/programs/$id", ['code' => 'BSIT', 'name' => 'BS Information Technology'])
            ->assertOk()
            ->assertJsonPath('name', 'BS Information Technology');
        $this->assertDatabaseHas('programs', ['id' => $id, 'name' => 'BS Information Technology']);

        // DELETE
        $this->deleteJson("/api/programs/$id")->assertNoContent();
        $this->assertDatabaseMissing('programs', ['id' => $id]);
    }

    public function test_validation_rejects_missing_and_duplicate_values(): void
    {
        $this->actingAs($this->user('registrar@ccc.test'));

        // required fields
        $this->postJson('/api/programs', [])->assertStatus(422)->assertJsonValidationErrors(['code', 'name']);

        // BSPA already exists (unique)
        $this->postJson('/api/programs', ['code' => 'BSPA', 'name' => 'Copy'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_a_program_with_students_cannot_be_deleted(): void
    {
        $this->actingAs($this->user('registrar@ccc.test'));
        $bspa = Program::where('code', 'BSPA')->firstOrFail();

        $this->deleteJson("/api/programs/{$bspa->id}")->assertStatus(422);
        $this->assertDatabaseHas('programs', ['id' => $bspa->id]);
    }

    public function test_student_and_faculty_cannot_manage_programs(): void
    {
        $juan = $this->student('CCC-2026-0001')->user;

        $this->actingAs($juan)->postJson('/api/programs', ['code' => 'X', 'name' => 'X'])->assertForbidden();
        $this->actingAs($this->user('faculty@ccc.test'))->getJson('/api/programs')->assertForbidden();
    }

    public function test_guest_is_not_allowed(): void
    {
        $this->getJson('/api/programs')->assertUnauthorized();
    }
}