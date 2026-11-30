<?php

namespace App\Http\Controllers;

use App\Support\StudentRecords;
use Illuminate\Http\Request;

// CONTROLLER (web version): a student's own schedule and grades, on two separate pages.
class MyRecordsController extends Controller
{
    // READ: /my-schedule (only official 'enrolled' classes)
    public function schedule(Request $request)
    {
        $student = $request->user()->student()->with('program')->firstOrFail();
        $rows = StudentRecords::schedule($student);

        return view('my_records.schedule', compact('student', 'rows'));
    }

    // READ: /my-grades (enrolled and dropped subjects)
    public function grades(Request $request)
    {
        $student = $request->user()->student()->with('program')->firstOrFail();
        $rows = StudentRecords::grades($student);

        return view('my_records.grades', compact('student', 'rows'));
    }
}