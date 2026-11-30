{{-- MY SCHEDULE (student): where and when my classes are.
     Only official 'enrolled' rows. Data comes from App\Support\StudentRecords::schedule(). --}}
@extends('layouts.app')
@section('title', 'My Schedule')
@section('content')
    <h1>My Schedule</h1>
    <p>{{ $student->student_number }} - {{ $student->program->code }} {{ $student->year_level }}{{ $student->section ? '-' . $student->section : '' }}</p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Term</th><th>Day</th><th>Time</th><th>Subject</th><th>Section</th><th>Room</th><th>Faculty</th>
        </tr>
        @forelse ($rows as $row)
            @php $section = $row->classSection; @endphp
            <tr>
                <td>{{ $section->school_year }} {{ $section->semester }}</td>
                <td>{{ $section->day ?? 'TBA' }}</td>
                <td>
                    @if ($section->start_time)
                        {{ substr($section->start_time, 0, 5) }}-{{ substr($section->end_time, 0, 5) }}
                    @else
                        TBA
                    @endif
                </td>
                <td>{{ $section->subject->code }} - {{ $section->subject->title }}</td>
                <td>{{ $section->section_name }}</td>
                <td>{{ $section->room ?? 'TBA' }}</td>
                <td>{{ $section->faculty->name }}</td>
            </tr>
        @empty
            <tr><td colspan="7">You have no official classes yet.</td></tr>
        @endforelse
    </table>
@endsection