{{-- ENROLLMENT PERIODS (registrar/admin): when each term's enrollment opens and closes.
     /enrollment-periods = list, ?create=1 = add form, ?edit=ID = edit form.
     Students can only send a request while their term's period is open. --}}
@extends('layouts.app')
@section('title', 'Enrollment Periods')
@section('content')
@if ($editing || request()->has('create'))

    {{-- PAGE 2: form only --}}
    <h1>{{ $editing ? 'Edit enrollment period' : 'Add enrollment period' }}</h1>
    <p><a href="{{ route('enrollment-periods.index') }}">&larr; Back to Enrollment Periods</a></p>

    <form method="POST" action="{{ $editing ? route('enrollment-periods.update', $editing) : route('enrollment-periods.store') }}">
        @csrf
        @if ($editing) @method('PUT') @endif

        <label>School year
            <input type="text" name="school_year" placeholder="2026-2027" pattern="\d{4}-\d{4}"
                   value="{{ old('school_year', $editing?->school_year) }}" required>
        </label><br>
        <label>Semester
            <select name="semester" required>
                @foreach (['1st', '2nd', 'Summer'] as $sem)
                    <option value="{{ $sem }}" @selected(old('semester', $editing?->semester) === $sem)>{{ $sem }}</option>
                @endforeach
            </select>
        </label><br>
        <label>Opens on
            <input type="date" name="opens_on" value="{{ old('opens_on', $editing?->opens_on?->toDateString()) }}" required>
        </label><br>
        <label>Closes on
            <input type="date" name="closes_on" value="{{ old('closes_on', $editing?->closes_on?->toDateString()) }}" required>
        </label><br>

        <button type="submit">Save</button>
        <a href="{{ route('enrollment-periods.index') }}">Cancel</a>
    </form>

@else

    {{-- PAGE 1: list only --}}
    <h1>Enrollment Periods</h1>
    <p>Students can only enroll between these dates (both days included, Philippine time).</p>
    <p><a href="{{ route('enrollment-periods.index', ['create' => 1]) }}">+ Add enrollment period</a></p>

    <table border="1" cellpadding="6">
        <tr><th>Term</th><th>Opens on</th><th>Closes on</th><th>State</th><th>Actions</th></tr>
        @forelse ($periods as $period)
            <tr>
                <td>{{ $period->term }}</td>
                <td>{{ $period->opens_on->format('M j, Y') }}</td>
                <td>{{ $period->closes_on->format('M j, Y') }}</td>
                <td>{{ $period->state }}</td>
                <td>
                    <a href="{{ route('enrollment-periods.index', ['edit' => $period->id]) }}">Edit</a>
                    <form method="POST" action="{{ route('enrollment-periods.destroy', $period) }}" style="display:inline"
                          onsubmit="return confirm('Delete this enrollment period?')">
                        @csrf
                        @method('DELETE')
                        <button type="submit">Delete</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="5">No enrollment periods yet.</td></tr>
        @endforelse
    </table>

@endif
@endsection