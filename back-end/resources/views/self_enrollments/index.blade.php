{{-- MY ENROLLMENT (student): /my-enrollment = my term requests, ?create=1 = request form.
     One request = the subjects of ONE term, up to my maximum units, only while that term's
     enrollment period is open (the term is fixed: it is the open one). A sent request cannot be changed.
     Flow: pending -> dean_recommended -> approved -> enrolled (or rejected with a remark). --}}
@extends('layouts.app')
@section('title', 'My Enrollment')
@section('content')

{{-- Shown on both pages when no period is open --}}
@php
    $closedNotice = $next
        ? "Enrollment is not yet open. Enrollment for {$next->term} opens on {$next->opens_on->format('F j, Y')}."
        : 'Enrollment is not yet open.';
@endphp

@if (request()->has('create'))

    {{-- PAGE 2: form only --}}
    <h1>Enroll for {{ $open?->term ?? 'a term' }}</h1>
    <p><a href="{{ route('self-enrollments.index') }}">&larr; Back to My Enrollment</a></p>

    @if (! $open)
        <p><strong>{{ $closedNotice }}</strong></p>
    @elseif ($sections->isEmpty())
        <p>There are no class sections you can choose for {{ $open->term }}.</p>
    @else
        <p>Enrollment is open until {{ $open->closes_on->format('F j, Y') }}.
           Maximum: <strong>{{ $student->max_units }} units</strong>.</p>

        {{-- Tick the subjects, then send ONE request --}}
        <form method="POST" action="{{ route('self-enrollments.store') }}"
              onsubmit="return confirm('Send this request? You cannot change it after.')">
            @csrf
            <table border="1" cellpadding="6">
                <tr><th></th><th>Subject</th><th>Units</th><th>Section</th><th>Schedule</th><th>Faculty</th></tr>
                @foreach ($sections as $section)
                    <tr>
                        <td>
                            <input type="checkbox" name="class_section_ids[]" value="{{ $section->id }}"
                                   @checked(in_array($section->id, old('class_section_ids', [])))>
                        </td>
                        <td>{{ $section->subject->code }} - {{ $section->subject->title }}</td>
                        <td>{{ $section->subject->units }}</td>
                        <td>{{ $section->section_name }}</td>
                        <td>{{ $section->schedule }}</td>
                        <td>{{ $section->faculty->name }}</td>
                    </tr>
                @endforeach
            </table>
            @error('class_section_ids') <p style="color:red">{{ $message }}</p> @enderror

            <button type="submit">Send request</button>
            <a href="{{ route('self-enrollments.index') }}">Cancel</a>
        </form>
    @endif

@else

    {{-- PAGE 1: list only --}}
    <h1>My Enrollment</h1>
    <p>{{ $student->student_number }} - {{ $student->program->code }} {{ $student->year_level }}
       (maximum {{ $student->max_units }} units per term)</p>
    <p>Your request goes to the Dean, then the President, then the Registrar.
       Only an "Enrolled" request is official and appears in My Schedule.</p>

    @if ($open)
        <p>Enrollment for {{ $open->term }} is open until {{ $open->closes_on->format('F j, Y') }}.
           <a href="{{ route('self-enrollments.index', ['create' => 1]) }}">+ Enroll for {{ $open->term }}</a></p>
    @else
        <p><strong>{{ $closedNotice }}</strong></p>
    @endif

    <table border="1" cellpadding="6">
        <tr>
            <th>Term</th><th>Subjects</th><th>Units</th><th>Status</th><th>Remarks</th><th>Sent</th>
        </tr>
        @forelse ($requests as $row)
            <tr>
                <td>{{ $row->term }}</td>
                <td>
                    @foreach ($row->enrollments as $subject)
                        {{ $subject->classSection->subject->code }}-{{ $subject->classSection->section_name }}
                        ({{ $subject->classSection->schedule }})@if ($subject->status === 'dropped') - dropped @endif<br>
                    @endforeach
                </td>
                <td>{{ $row->total_units }}</td>
                <td>{{ $row->status_label }}</td>
                {{-- {{ }} escapes the text, so a remark cannot run a script (XSS protection) --}}
                <td>{{ $row->remarks ?? '-' }}</td>
                <td>{{ $row->submitted_at?->format('Y-m-d H:i') ?? '-' }}</td>
            </tr>
        @empty
            <tr><td colspan="6">You have no requests yet.</td></tr>
        @endforelse
    </table>

@endif
@endsection