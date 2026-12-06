{{-- LOGIN PAGE: ONE login for every role (student, faculty, registrar, dean, president, admin). --}}
{{-- After login, each role is sent to its own dashboard (LoginGate::homeRouteFor). --}}
<!DOCTYPE html>
<html lang="en">
{{-- Page settings: UTF-8 text and the title shown on the browser tab --}}
<head><meta charset="UTF-8"><title>Login</title></head>
<body>
    {{-- Main page title --}}
    <h1>Login</h1>

    {{-- Green message (example: "Password changed. You can log in now.") --}}
    @if (session('success'))
        <p style="color:green">{{ session('success') }}</p>
    @endif

    {{-- Red list of errors (example: "Invalid credentials.") --}}
    @if ($errors->any())
        <ul style="color:red">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('login') }}">
        {{-- @csrf adds a hidden token that protects the form against fake requests --}}
        @csrf

        {{-- One box for everyone: students type their student number, everyone else types their email --}}
        {{-- old('login') keeps what the user typed after a failed login --}}
        <label>Student number or email <input type="text" name="login" value="{{ old('login') }}" required></label><br>

        {{-- Password box (the typed characters are hidden) --}}
        <label>Password <input type="password" name="password" required></label><br>
        {{-- Submit button: sends the form to the controller with POST --}}
        <button type="submit">Login</button>
    </form>

    {{-- Link to the Forgot password page --}}
    <p><a href="{{ route('password.request') }}">Forgot password?</a></p>
</body>
</html>