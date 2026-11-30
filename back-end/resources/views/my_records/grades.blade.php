{{-- MY GRADES (student): my grade and remarks per subject.
     Enrolled and dropped rows. Data comes from App\Support\StudentRecords::grades(). --}}
@extends('layouts.app')
@section('title', 'My Grades')
@section('content')
    <h1>My Grades</h1>
    <p>{{ $student->student_number }} - {{ $student->program->code }} {{ $student->year_level }}{{ $student->section ? '-' . $student->section : '' }}</p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Term</th><th>Subject</th><th>Units</th><th>Grade</th><th>Remarks</th>
        </tr>
        @forelse ($rows as $row)
            <tr>
                <td>{{ $row->classSection->school_year }} {{ $row->classSection->semester }}</td>
                <td>{{ $row->classSection->subject->code }} - {{ $row->classSection->subject->title }}</td>
                <td>{{ $row->classSection->subject->units }}</td>
                <td>{{ $row->grade?->grade ?? '-' }}</td>
                {{-- Remarks: Passed / Failed (set by a database trigger), Dropped, or no grade yet --}}
                <td>{{ $row->grade?->remarks ?? 'No grade yet' }}</td>
            </tr>
        @empty
            <tr><td colspan="5">You have no grades yet.</td></tr>
        @endforelse
    </table>
@endsection