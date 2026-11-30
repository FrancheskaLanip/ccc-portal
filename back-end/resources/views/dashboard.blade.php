{{-- DASHBOARD: what each role sees after login. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Dashboard</title></head>
<body>
    <h1>Dashboard</h1>
    {{-- auth()->user() is the logged-in user --}}
    <p>Welcome, {{ auth()->user()->name }}</p>

    {{-- Message from the controller (example: "Password changed.") --}}
    @if (session('success'))
        <p style="color:green">{{ session('success') }}</p>
    @endif

    {{-- Students see their own class and enrollment status ($student comes from DashboardController) --}}
    @if ($student)
        <p>Class: {{ $student->program->code }} {{ $student->year_level }}{{ $student->section ? '-' . $student->section : '' }}</p>
        <p>Status: <strong>{{ $student->enrollment_status }}</strong></p>

        @if ($student->enrollment_status === 'Enrolled')
            <p>You are officially enrolled.</p>
        @else
            <p>Wait for the registrar to officially enroll you.</p>
        @endif

    @endif

    {{-- Links for admin and registrar only --}}
    @if (in_array(auth()->user()->role, ['admin', 'registrar']))
        <p><a href="{{ route('staff') }}">Staff page</a></p>
        <p><a href="{{ route('programs.index') }}">Programs</a></p>
        <p><a href="{{ route('students.index') }}">Students</a></p>
        <p><a href="{{ route('subjects.index') }}">Subjects</a></p>
        <p><a href="{{ route('class-sections.index') }}">Class Sections</a></p>
        <p><a href="{{ route('enrollments.index') }}">Enrollments</a></p>
    @endif

    {{-- Student: schedule, grades and subject requests (each on its own page) --}}
    @if (auth()->user()->role === 'student')
        <p><a href="{{ route('my-schedule') }}">My Schedule</a></p>
        <p><a href="{{ route('my-grades') }}">My Grades</a></p>
        <p><a href="{{ route('self-enrollments.index') }}">My Enrollment (request subjects)</a></p>
    @endif

    {{-- Dean, president, registrar and admin: the approval queue --}}
    @if (in_array(auth()->user()->role, ['dean', 'president', 'registrar', 'admin']))
        <p><a href="{{ route('approvals.index') }}">Approvals</a></p>
    @endif

    {{-- Link for faculty only --}}
    @if (auth()->user()->role === 'faculty')
        <p><a href="{{ route('my-classes') }}">My Classes</a></p>
    @endif

    {{-- Links for admin only --}}
    @if (auth()->user()->role === 'admin')
        <p><a href="{{ route('admin') }}">Admin page</a></p>
        <p><a href="{{ route('users.index') }}">Manage accounts</a></p>
    @endif

    {{-- Everyone can read announcements and change their own password --}}
    <p><a href="{{ route('announcements.index') }}">Announcements</a></p>
    <p><a href="{{ route('password.change') }}">Change password</a></p>

    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit">Logout</button>
    </form>
</body>
</html>