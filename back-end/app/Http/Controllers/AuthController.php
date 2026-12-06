<?php

namespace App\Http\Controllers;

use App\Support\LoginGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

// CONTROLLER (web version): the ONE login and the logout for the Blade pages.
// Every role uses the same login page. After login, LoginGate sends each role to its own dashboard.
class AuthController extends Controller
{
    // Show the one login form.
    // A logged-in user never gets here: the "guest" middleware sends them to their own dashboard.
    public function showLogin()
    {
        return view('auth.login');
    }

    // Check the login form when it is submitted
    public function login(Request $request)
    {
        // Validation: stop here and show errors if a field is missing
        $request->validate([
            'login' => ['required', 'string', 'max:255'],   // student number or email
            'password' => ['required', 'string'],
        ]);

        // Student number -> that student's email; email -> the same email; nothing found -> null
        $email = LoginGate::emailFor($request->login);

        // Auth::attempt checks the email and the hashed password.
        // Unknown account or wrong password: the SAME message, so it does not reveal which one was wrong.
        if (! $email || ! Auth::attempt(['email' => $email, 'password' => $request->password])) {
            return back()->withErrors(['login' => LoginGate::FAILED])->onlyInput('login');
        }

        // New session id after login (protects against session fixation)
        $request->session()->regenerate();

        // Always go to the user's OWN dashboard. A page saved before login ("intended") could belong
        // to another role (or be /staff or /admin), so it is forgotten and never used.
        $request->session()->forget('url.intended');

        return redirect()->route(LoginGate::homeRouteFor($request->user()->role));
    }

    // Log out: clear the session and go back to the one login page
    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();       // destroy the session
        $request->session()->regenerateToken();  // new CSRF token

        return redirect()->route('login');
    }
}