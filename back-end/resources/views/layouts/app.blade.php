{{-- LAYOUT: the shared page frame. Other pages fill in the title and content below. --}}
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    {{-- @yield shows the page title; "CCC Portal" is the default --}}
    <title>@yield('title', 'CCC Portal')</title>
</head>

<body>
    {{-- Top menu: links use route names from routes/web.php --}}
    <nav>
        <a href="{{ route('dashboard') }}">Dashboard</a>
        | <a href="{{ route('announcements.index') }}">Announcements</a>
        | <a href="{{ route('programs.index') }}">Programs</a>
        | <a href="{{ route('students.index') }}">Students</a>
        | <a href="{{ route('subjects.index') }}">Subjects</a>
        | <a href="{{ route('class-sections.index') }}">Class Sections</a>
        | <a href="{{ route('enrollments.index') }}">Enrollments</a>
        | <a href="{{ route('enrollment-periods.index') }}">Enrollment Periods</a>
        {{-- Logout is a POST form (not a link) and needs @csrf --}}
        @if (auth()->user()->role === 'faculty')
        | <a href="{{ route('my-classes') }}">My Classes</a>
        @endif
        {{-- Enrollment approval flow --}}
        @if (auth()->user()->role === 'student')
        | <a href="{{ route('my-schedule') }}">My Schedule</a>
        | <a href="{{ route('my-grades') }}">My Grades</a>
        | <a href="{{ route('self-enrollments.index') }}">My Enrollment</a>
        @endif
        @if (in_array(auth()->user()->role, ['dean', 'president', 'registrar', 'admin']))
        | <a href="{{ route('approvals.index') }}">Approvals</a>
        @endif
        <form method="POST" action="{{ route('logout') }}" style="display:inline">
            @csrf
            <button type="submit">Logout</button>
        </form>
    </nav>
    <hr>

    {{-- Green message after a successful action (set with ->with('success', ...) in controllers) --}}
    @if (session('success'))
    <p style="color:green">{{ session('success') }}</p>
    @endif

    {{-- Red list of validation errors --}}
    @if ($errors->any())
    <ul style="color:red">
        @foreach ($errors->all() as $error)
        <li>{{ $error }}</li>
        @endforeach
    </ul>
    @endif

    {{-- The page content goes here --}}
    @yield('content')
</body>

</html>