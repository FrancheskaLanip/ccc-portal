{{-- APPROVALS: /approvals = my queue, ?edit=ID = decision form for one request.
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
        Subject: {{ $current->classSection->subject->code }} - {{ $current->classSection->subject->title }}
        ({{ $current->classSection->subject->units }} units)<br>
        Section: {{ $current->classSection->section_name }},
        {{ $current->classSection->school_year }} {{ $current->classSection->semester }},
        {{ $current->classSection->schedule }}<br>
        Faculty: {{ $current->classSection->faculty->name }}<br>
        Status: {{ $current->status_label }}<br>
        @if ($current->dean)
            Recommended by: {{ $current->dean->name }} ({{ $current->dean_at?->format('Y-m-d H:i') }})<br>
        @endif
        @if ($current->president)
            Approved by: {{ $current->president->name }} ({{ $current->president_at?->format('Y-m-d H:i') }})<br>
        @endif
        Remarks so far: {{ $current->remarks ?? '-' }}
    </p>

    <form method="POST" action="{{ route('approvals.update', $current) }}">
        @csrf
        @method('PATCH')
        <label>Remarks (required when rejecting)<br>
            <textarea name="remarks" rows="3" cols="50" maxlength="500">{{ old('remarks') }}</textarea>
        </label><br>

        <button type="submit" name="action" value="approve">{{ $steps['approve'] }}</button>
        <button type="submit" name="action" value="reject" onclick="return confirm('Reject this request?')">Reject</button>
        <a href="{{ route('approvals.index') }}">Cancel</a>
    </form>

@else

    {{-- PAGE 1: list only --}}
    <h1>Approvals</h1>
    <p>{{ $steps['queue'] }}</p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Student</th><th>Program</th><th>Subject</th><th>Section</th><th>Term</th>
            <th>Schedule</th><th>Remarks</th><th>Sent</th><th>Action</th>
        </tr>
        @forelse ($queue as $row)
            <tr>
                <td>{{ $row->student->student_number }} - {{ $row->student->last_name }}</td>
                <td>{{ $row->student->program->code }} {{ $row->student->year_level }}</td>
                <td>{{ $row->classSection->subject->code }}</td>
                <td>{{ $row->classSection->section_name }}</td>
                <td>{{ $row->classSection->school_year }} {{ $row->classSection->semester }}</td>
                <td>{{ $row->classSection->schedule }}</td>
                <td>{{ $row->remarks ?? '-' }}</td>
                <td>{{ $row->submitted_at?->format('Y-m-d H:i') ?? '-' }}</td>
                <td><a href="{{ route('approvals.index', ['edit' => $row->id]) }}">Open</a></td>
            </tr>
        @empty
            <tr><td colspan="9">Nothing is waiting for you.</td></tr>
        @endforelse
    </table>

@endif
@endsection