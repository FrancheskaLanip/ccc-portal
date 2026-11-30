{{-- MY ENROLLMENT (student): /my-enrollment = my requests, ?create=1 = request form.
     Flow: pending -> dean_recommended -> approved -> enrolled (or rejected with a remark). --}}
@extends('layouts.app')
@section('title', 'My Enrollment')
@section('content')
@if (request()->has('create'))

    {{-- PAGE 2: form only --}}
    <h1>Request a subject</h1>
    <p><a href="{{ route('self-enrollments.index') }}">&larr; Back to My Enrollment</a></p>

    <form method="POST" action="{{ route('self-enrollments.store') }}">
        @csrf
        <label>Class section
            <select name="class_section_id" required>
                <option value="">Choose a class section</option>
                @foreach ($sections as $section)
                    <option value="{{ $section->id }}" @selected(old('class_section_id') == $section->id)>
                        {{ $section->subject->code }}-{{ $section->section_name }} {{ $section->subject->title }}
                        ({{ $section->school_year }} {{ $section->semester }}) {{ $section->schedule }}
                    </option>
                @endforeach
            </select>
        </label><br>

        <button type="submit">Send request</button>
        <a href="{{ route('self-enrollments.index') }}">Cancel</a>
    </form>

@else

    {{-- PAGE 1: list only --}}
    <h1>My Enrollment</h1>
    <p>{{ $student->student_number }} - {{ $student->program->code }} {{ $student->year_level }}</p>
    <p>Your request goes to the Dean, then the President, then the Registrar.
       Only "enrolled" subjects are official and appear in My Subjects.</p>
    <p><a href="{{ route('self-enrollments.index', ['create' => 1]) }}">+ Request a subject</a></p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Subject</th><th>Section</th><th>Term</th><th>Schedule</th>
            <th>Faculty</th><th>Status</th><th>Remarks</th><th>Sent</th><th>Action</th>
        </tr>
        @forelse ($requests as $row)
            <tr>
                <td>{{ $row->classSection->subject->code }} - {{ $row->classSection->subject->title }}</td>
                <td>{{ $row->classSection->section_name }}</td>
                <td>{{ $row->classSection->school_year }} {{ $row->classSection->semester }}</td>
                <td>{{ $row->classSection->schedule }}</td>
                <td>{{ $row->classSection->faculty->name }}</td>
                <td>{{ $row->status_label }}</td>
                {{-- {{ }} escapes the text, so a remark cannot run a script (XSS protection) --}}
                <td>{{ $row->remarks ?? '-' }}</td>
                <td>{{ $row->submitted_at?->format('Y-m-d H:i') ?? '-' }}</td>
                <td>
                    @if ($row->status === 'rejected')
                        <form method="POST" action="{{ route('self-enrollments.resubmit', $row) }}" style="display:inline"
                              onsubmit="return confirm('Send this request again?')">
                            @csrf
                            @method('PATCH')
                            <button type="submit">Resubmit</button>
                        </form>
                    @else
                        -
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="9">You have no requests yet.</td></tr>
        @endforelse
    </table>

@endif
@endsection