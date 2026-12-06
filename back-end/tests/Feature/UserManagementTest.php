<?php

namespace Tests\Feature;

use Tests\TestCase;

// USER ACCOUNTS (admin only): creating dean/president accounts and deleting safely.
// A faculty who still handles class sections must not be deleted
// (class_sections.faculty_id is ON DELETE RESTRICT), and the admin must get a clear message, not a 500 error.
class UserManagementTest extends TestCase
{
    public function test_admin_can_create_dean_and_president_accounts(): void
    {
        $this->actingAs($this->user('admin@ccc.test'));

        foreach (['dean', 'president'] as $role) {
            $this->postJson('/api/users', ['name' => "New $role", 'email' => "new.$role@ccc.test", 'role' => $role])
                ->assertCreated();

            $this->assertDatabaseHas('users', ['email' => "new.$role@ccc.test", 'role' => $role]);
        }
    }

    public function test_admin_cannot_create_a_student_or_unknown_role_here(): void
    {
        $this->actingAs($this->user('admin@ccc.test'));

        foreach (['student', 'superadmin'] as $role) {
            $this->postJson('/api/users', ['name' => 'X', 'email' => "x.$role@ccc.test", 'role' => $role])
                ->assertStatus(422)
                ->assertJsonValidationErrors('role');
        }
    }

    public function test_admin_cannot_delete_a_faculty_who_has_sections_api(): void
    {
        $this->makeSection();   // make sure faculty@ccc.test handles at least one section
        $faculty = $this->user('faculty@ccc.test');

        $this->actingAs($this->user('admin@ccc.test'))
            ->deleteJson("/api/users/{$faculty->id}")
            ->assertStatus(422)                       // friendly validation error, not 500
            ->assertJsonValidationErrors('user');

        $this->assertDatabaseHas('users', ['id' => $faculty->id]);   // still there
    }

    public function test_admin_cannot_delete_a_faculty_who_has_sections_web(): void
    {
        $this->makeSection();
        $faculty = $this->user('faculty@ccc.test');

        $this->actingAs($this->user('admin@ccc.test'))
            ->from('/users')
            ->delete("/users/{$faculty->id}")
            ->assertRedirect('/users')
            ->assertSessionHasErrors('user');

        $this->assertDatabaseHas('users', ['id' => $faculty->id]);
    }

    public function test_admin_cannot_delete_own_account(): void
    {
        $admin = $this->user('admin@ccc.test');

        $this->actingAs($admin)
            ->deleteJson("/api/users/{$admin->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors('user');

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }
}