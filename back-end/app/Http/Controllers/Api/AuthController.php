<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\LoginGate;
use App\Support\PasswordRecovery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

// CONTROLLER (API version): the ONE login, logout and passwords for the React site.
// It answers with JSON instead of HTML pages.
class AuthController extends Controller
{
    // Who is logged in right now? (React calls this when a page loads)
    // The answer also has "home": the path of the user's own dashboard.
    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json($user ? $this->withHome($user) : null);
    }

    // Check the login sent by React (same rules as the web login)
    public function login(Request $request)
    {
        $request->validate([
            'login' => ['required', 'string', 'max:255'],   // student number or email
            'password' => ['required', 'string'],
        ]);

        // Student number -> that student's email; email -> the same email; nothing found -> null
        $email = LoginGate::emailFor($request->login);

        // Unknown account or wrong password -> the SAME error message for both
        if (! $email || ! Auth::attempt(['email' => $email, 'password' => $request->password])) {
            throw ValidationException::withMessages(['login' => LoginGate::FAILED]);
        }

        // New session id after login (protects against session fixation)
        $request->session()->regenerate();

        // React saves this user (name, role) and opens "home", the user's own dashboard
        return response()->json($this->withHome($request->user()));
    }

    // Log out and destroy the session (React then opens the one login page)
    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();   // empty 204 response
    }

    // Forgot password: the user sent their email
    public function forgot(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);

        // First time: login credentials. After that: a reset code.
        PasswordRecovery::request($request->email);

        // Same message whether or not the email exists
        return ['message' => 'If the email is registered, we sent an email to it. Check your inbox.'];
    }

    // Reset password: the user sent the 6-digit code and a new password
    public function reset(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'confirmed', 'min:8'],
        ]);

        if (! PasswordRecovery::reset($data['email'], $data['code'], $data['password'])) {
            throw ValidationException::withMessages(['code' => 'The code is wrong or has expired. Ask for a new one.']);
        }

        return ['message' => 'Password changed. You can log in now.'];
    }

    // Change password while logged in
    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],   // must match the old password
            'password' => ['required', 'confirmed', 'min:8', 'different:current_password'],
        ]);

        $user = $request->user();
        $user->password = Hash::make($request->password);   // never store a plain password
        $user->save();

        return response()->noContent();
    }

    // The user as JSON, plus "home" (example: "/student/dashboard") from the one helper LoginGate
    private function withHome(User $user): array
    {
        return $user->toArray() + ['home' => LoginGate::homeUrlFor($user->role)];
    }
}