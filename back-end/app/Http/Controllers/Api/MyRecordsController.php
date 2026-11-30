<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\StudentRecords;
use Illuminate\Http\Request;

// CONTROLLER (API version): a student's own schedule and grades, as JSON for React.
class MyRecordsController extends Controller
{
    // GET /api/my-schedule
    public function schedule(Request $request)
    {
        return StudentRecords::schedule($request->user()->student()->firstOrFail());
    }

    // GET /api/my-grades
    public function grades(Request $request)
    {
        return StudentRecords::grades($request->user()->student()->firstOrFail());
    }
}