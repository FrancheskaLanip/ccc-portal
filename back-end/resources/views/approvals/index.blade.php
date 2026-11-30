{{-- APPROVALS: /approvals = my queue, ?edit=ID = decision form for one request.
     One request = one student's subjects for one term; it is approved or rejected as a whole.
     dean: pending | president: dean_recommended | registrar/admin: approved --}}
@extends('layouts.app')
@section('title', 'Approvals')
@php
    // What "approve" means for each role
    $steps = [
        'dean' => ['queue' => 'Pending requests', 'approve' => 'Recommend'],
        'president' => ['queue' => 'Recommended by the Dean', 'approve' => 'Approve'],
        'registrar' => ['queue' => 'Approved by the President', 'approve' => 'Record as enrolled'],
        'admin' => ['queue' => 'Approved by the President', 'approve' => 'Record as enrolled'],
    ][$role];
@endphp
@section('content')
@if ($current)

    {{-- PAGE 2: decision form only --}}
    <h1>Decide on a request</h1>
    <p><a href="{{ route('approvals.index') }}">&larr; Back to Approvals</a></p>

    <p>
        Student: {{ $current->student->student_number }} - {{ $current->student->last_name }}, {{ $current->student->first_name }}
        ({{ $current->student->program->code }} {{ $current->student->year_level }})<br>
        Term: {{ $current->term }}<br>
        Units: {{ $current->total_units }} of {{ $current->student->max_units }} maximum<br>
        Status: {{ $current->status_label }}<br>
        @if ($current->dean)
            Recommended by: {{ $current->dean->name }} ({{ $current->dean_at?->format('Y-m-d H:i') }})<br>
        @endif
        @if ($current->president)
            Approved by: {{ $current->president->name }} ({{ $current->president_at?->format('Y-m-d H:i') }})<br>
        @endif
        Remarks so far: {{ $current->remarks ?? '-' }}
    </p>

    <table border="1" cellpadding="6">
        <tr><th>Subject</th><th>Units</th><th>Section</th><th>Schedule</th><th>Faculty</th></tr>
        @foreach ($current->enrollments as $subject)
            <tr>
                <td>{{ $subject->classSection->subject->code }} - {{ $subject->classSection->subject->title }}</td>
                <td>{{ $subject->classSection->subject->units }}</td>
                <td>{{ $subject->classSection->section_name }}</td>
                <td>{{ $subject->classSection->schedule }}</td>
                <td>{{ $subject->classSection->faculty->name }}</td>
            </tr>
        @endforeach
    </table>

    <form method="POST" action="{{ route('approvals.update', $current) }}">
        @csrf
        @method('PATCH')
        <label>Remarks (required when rejecting)<br>
            <textarea name="remarks" rows="3" cols="50" maxlength="500">{{ old('remarks') }}</textarea>
        </label><br>

        <button type="submit" name="action" value="approve">{{ $steps['approve'] }}</button>
        <button type="submit" name="action" value="reject" onclick="return confirm('Reject this whole request?')">Reject</button>
        <a href="{{ route('approvals.index') }}">Cancel</a>
    </form>

@else

    {{-- PAGE 1: list only --}}
    <h1>Approvals</h1>
    <p>{{ $steps['queue'] }}</p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Student</th><th>Program</th><th>Term</th><th>Subjects</th><th>Units</th>
            <th>Remarks</th><th>Sent</th><th>Action</th>
        </tr>
        @forelse ($queue as $row)
            <tr>
                <td>{{ $row->student->student_number }} - {{ $row->student->last_name }}</td>
                <td>{{ $row->student->program->code }} {{ $row->student->year_level }}</td>
                <td>{{ $row->term }}</td>
                <td>{{ $row->enrollments->map(fn ($e) => $e->classSection->subject->code)->join(', ') }}</td>
                <td>{{ $row->total_units }}</td>
                <td>{{ $row->remarks ?? '-' }}</td>
                <td>{{ $row->submitted_at?->format('Y-m-d H:i') ?? '-' }}</td>
                <td><a href="{{ route('approvals.index', ['edit' => $row->id]) }}">Open</a></td>
            </tr>
        @empty
            <tr><td colspan="8">Nothing is waiting for you.</td></tr>
        @endforelse
    </table>

@endif
@endsection