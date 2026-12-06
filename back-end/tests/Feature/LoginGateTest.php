<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\LoginGate;
use Tests\TestCase;

// ONE LOGIN FOR EVERYONE, then a GATE: each role lands on its own dashboard
// and can never open another role's pages (web: 403 from the role middleware).
class LoginGateTest extends TestCase
{
    // role => [what the user types in "Student number or email", that role's own dashboard]
    private const ACCOUNTS = [
        'student' => ['CCC-2026-0001', '/student/dashboard'],
        'faculty' => ['faculty@ccc.test', '/faculty/dashboard'],
        'registrar' => ['registrar@ccc.test', '/registrar/dashboard'],
        'dean' => ['dean@ccc.test', '/dean/dashboard'],
        'president' => ['president@ccc.test', '/president/dashboard'],
        'admin' => ['admin@ccc.test', '/admin/dashboard'],
    ];

    // The seeded account of a role
    private function userOf(string $role): User
    {
        $login = self::ACCOUNTS[$role][0];

        return $role === 'student' ? $this->student($login)->user : $this->user($login);
    }

    public function test_each_role_uses_the_one_login_page_and_lands_on_its_own_dashboard(): void
    {
        foreach (self::ACCOUNTS as $role => [$login, $home]) {
            $this->post('/login', ['login' => $login, 'password' => 'password'])->assertRedirect($home);
            $this->assertAuthenticatedAs($this->userOf($role));
            $this->get($home)->assertOk();

            // Logout returns to the one login page
            $this->post('/logout')->assertRedirect('/login');
            $this->assertGuest();
        }
    }

    public function test_each_role_uses_the_one_api_login_and_gets_its_own_home(): void
    {
        foreach (self::ACCOUNTS as $role => [$login, $home]) {
            $this->postJson('/api/login', ['login' => $login, 'password' => 'password'])
                ->assertOk()
                ->assertJsonPath('role', $role)
                ->assertJsonPath('home', $home);

            $this->getJson('/api/me')->assertOk()->assertJsonPath('home', $home);

            $this->postJson('/api/logout')->assertNoContent();
            $this->assertGuest();
        }
    }

    public function test_each_role_gets_403_on_every_other_dashboard(): void
    {
        foreach (self::ACCOUNTS as $role => [, $home]) {
            $user = $this->userOf($role);

            foreach (self::ACCOUNTS as $other => [, $otherHome]) {
                $response = $this->actingAs($user)->get($otherHome);
                $other === $role ? $response->assertOk() : $response->assertForbidden();
            }
        }
    }

    public function test_student_cannot_open_any_page_of_another_role(): void
    {
        $juan = $this->userOf('student');

        $webPages = [
            '/faculty/dashboard', '/registrar/dashboard', '/dean/dashboard', '/president/dashboard', '/admin/dashboard',
            '/my-classes', '/approvals', '/students', '/enrollments', '/users', '/staff', '/admin',
        ];
        foreach ($webPages as $page) {
            $this->actingAs($juan)->get($page)->assertForbidden();
        }

        foreach (['/api/my-classes', '/api/approvals', '/api/students', '/api/users'] as $page) {
            $this->actingAs($juan)->getJson($page)->assertForbidden();
        }
    }

    public function test_a_logged_in_user_who_opens_the_login_page_goes_to_their_own_dashboard(): void
    {
        foreach (self::ACCOUNTS as $role => [, $home]) {
            $this->actingAs($this->userOf($role))->get('/login')->assertRedirect($home);
        }
    }

    public function test_the_old_dashboard_url_sends_each_role_to_its_own_dashboard(): void
    {
        foreach (self::ACCOUNTS as $role => [, $home]) {
            $this->actingAs($this->userOf($role))->get('/dashboard')->assertRedirect($home);
        }
    }

    public function test_after_logout_the_dashboard_is_closed(): void
    {
        $this->actingAs($this->userOf('registrar'))->post('/logout')->assertRedirect('/login');
        $this->assertGuest();

        $this->get('/registrar/dashboard')->assertRedirect('/login');
    }

    public function test_login_never_goes_to_a_page_saved_before_login(): void
    {
        // A guest opens a staff page, is sent to login, then logs in as a student: the student dashboard, not that page
        $this->get('/enrollments')->assertRedirect('/login');
        $this->post('/login', ['login' => 'CCC-2026-0001', 'password' => 'password'])->assertRedirect('/student/dashboard');
        $this->post('/logout');

        // The registrar and the admin go to their own dashboards, never to /staff or /admin
        $this->get('/staff')->assertRedirect('/login');
        $this->post('/login', ['login' => 'registrar@ccc.test', 'password' => 'password'])->assertRedirect('/registrar/dashboard');
        $this->post('/logout');

        $this->get('/admin')->assertRedirect('/login');
        $this->post('/login', ['login' => 'admin@ccc.test', 'password' => 'password'])->assertRedirect('/admin/dashboard');
    }

    public function test_wrong_credentials_always_show_the_same_message_web(): void
    {
        $wrong = [
            ['CCC-2026-0001', 'wrong-password'],   // real student number, wrong password
            ['CCC-9999-9999', 'password'],         // unknown student number
            ['registrar@ccc.test', 'wrong'],       // real email, wrong password
            ['nobody@ccc.test', 'password'],       // unknown email
        ];

        foreach ($wrong as [$login, $password]) {
            $this->from('/login')
                ->post('/login', ['login' => $login, 'password' => $password])
                ->assertRedirect('/login')
                ->assertSessionHasErrors(['login' => LoginGate::FAILED]);
            $this->assertGuest();
        }
    }

    public function test_wrong_credentials_always_show_the_same_message_api(): void
    {
        foreach ([['CCC-2026-0001', 'wrong'], ['CCC-9999-9999', 'password'], ['dean@ccc.test', 'wrong'], ['nobody@ccc.test', 'password']] as [$login, $password]) {
            $this->postJson('/api/login', ['login' => $login, 'password' => $password])
                ->assertStatus(422)
                ->assertJsonPath('errors.login.0', LoginGate::FAILED);
            $this->assertGuest();
        }
    }
}