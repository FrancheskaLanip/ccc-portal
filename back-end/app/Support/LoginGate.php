<?php

namespace App\Support;

use App\Models\Student;

// THE LOGIN GATE: one login page for everyone, then each role goes to its OWN dashboard.
// This is the ONLY place that says which dashboard belongs to which role. It is used by:
//   - the web login and the API login (after a correct password)
//   - the "guest" middleware (a logged-in user who opens /login goes to their dashboard)
//   - the old /dashboard URL (it sends each user to their own dashboard)
//   - the React app (the API sends the path as "home")
class LoginGate
{
    // The one message for EVERY failed login: unknown student number, unknown email or wrong password.
    // It never says which part was wrong, so nobody can find out which accounts exist.
    public const FAILED = 'Invalid credentials.';

    // role => route name of that role's dashboard (the routes are in routes/web.php)
    public const HOME_ROUTES = [
        'student' => 'student.dashboard',
        'faculty' => 'faculty.dashboard',
        'registrar' => 'registrar.dashboard',
        'dean' => 'dean.dashboard',
        'president' => 'president.dashboard',
        'admin' => 'admin.dashboard',
    ];

    // The route name of a role's own dashboard. Example: 'student' -> 'student.dashboard'
    public static function homeRouteFor(?string $role): string
    {
        // A role that is not in the list has no area (the database CHECK allows only these six roles anyway)
        abort_unless(isset(self::HOME_ROUTES[$role]), 403);

        return self::HOME_ROUTES[$role];
    }

    // The same dashboard as a path. Example: 'student' -> '/student/dashboard' (React uses this path)
    public static function homeUrlFor(?string $role): string
    {
        return route(self::homeRouteFor($role), [], false);   // false = path only, without http://host
    }

    // One input for everyone: "Student number or email".
    //   - with an @ it is an email (faculty, staff, or a student who types their email)
    //   - without an @ it is a student number, so we look up the email of that student's account
    // Returns null when no account matches (the controller then shows the FAILED message).
    public static function emailFor(string $login): ?string
    {
        $login = trim($login);

        if (str_contains($login, '@')) {
            return $login;
        }

        // Before login nobody is identified, so RLS would hide every student row.
        // Rls::asSystem() allows this one read-only lookup (the same lookup as before).
        return Rls::asSystem(fn () => Student::with('user')->where('student_number', $login)->first()?->user?->email);
    }
}