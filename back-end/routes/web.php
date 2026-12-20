<?php

// ROUTES: this file maps each URL to the code that handles it.
// Flow of a request: route -> middleware -> controller -> model -> view.

use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\MyRecordsController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClassSectionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\EnrollmentPeriodController;
use App\Http\Controllers\GradeController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\ProgramController;
use App\Http\Controllers\SelfEnrollmentController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\UserController;
use App\Support\LoginGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The home page sends everyone to the ONE login page (the same page for every role)
Route::get('/', fn () => redirect()->route('login'));

// Pages for people who are NOT logged in yet ("guest" middleware)
Route::middleware('guest')->group(function () {
    // The ONE login page for every role: show the form, then check it when it is submitted.
    // A logged-in user who opens /login is sent to their own dashboard (see bootstrap/app.php).
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);

    // Forgot password: ask for the email (throttle = max 6 tries per minute)
    Route::get('/forgot-password', [PasswordResetController::class, 'showForgot'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'send'])->middleware('throttle:6,1')->name('password.email');
    // Reset password: enter the 6-digit code and the new password
    Route::get('/reset-password', [PasswordResetController::class, 'showReset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:6,1')->name('password.reset.update');
});

// Pages only for logged-in users ("auth" middleware)
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // THE GATE: one dashboard per role. "role:student" lets only students in; any other role gets 403,
    // so another role's dashboard is never shown. All six use the same DashboardController and view,
    // which already show each role its own content.
    Route::get('/student/dashboard', [DashboardController::class, 'index'])->middleware('role:student')->name('student.dashboard');
    Route::get('/faculty/dashboard', [DashboardController::class, 'index'])->middleware('role:faculty')->name('faculty.dashboard');
    Route::get('/registrar/dashboard', [DashboardController::class, 'index'])->middleware('role:registrar')->name('registrar.dashboard');
    Route::get('/dean/dashboard', [DashboardController::class, 'index'])->middleware('role:dean')->name('dean.dashboard');
    Route::get('/president/dashboard', [DashboardController::class, 'index'])->middleware('role:president')->name('president.dashboard');
    Route::get('/admin/dashboard', [DashboardController::class, 'index'])->middleware('role:admin')->name('admin.dashboard');

    // The old /dashboard URL sends each user to their OWN dashboard, so old links keep working.
    // reflash() keeps a message such as "Password changed." for the next page.
    Route::get('/dashboard', function (Request $request) {
        /** @var \Illuminate\Session\Store $session  (the real session class, which has reflash()) */
        $session = $request->session();
        $session->reflash();

        return redirect()->route(LoginGate::homeRouteFor($request->user()->role));
    })->name('dashboard');

    // Any logged-in user can change their own password
    Route::get('/password/change', [PasswordController::class, 'edit'])->name('password.change');
    Route::post('/password/change', [PasswordController::class, 'update'])->name('password.change.update');

    // Role protection: "role:admin,registrar" means only those roles may enter
    Route::get('/staff', fn () => view('staff'))
        ->middleware('role:admin,registrar')->name('staff');

    Route::get('/admin', fn () => view('admin'))
        ->middleware('role:admin')->name('admin');

    // Everyone logged in can read announcements (what they see is filtered by the database)
    Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements.index');

    // Admin and registrar: manage programs, students, subjects, class sections, enrollments and announcements
    Route::middleware('role:admin,registrar')->group(function () {
        // resource() creates index, create, store, edit, update, destroy routes at once
        Route::resource('programs', ProgramController::class)->except('show');
        Route::resource('students', StudentController::class)->except('show');
        // Registrar confirms that a student is officially enrolled
        Route::patch('/students/{student}/enroll', [StudentController::class, 'enroll'])->name('students.enroll');

        // Subjects and class sections (one page each: list + add/edit form)
        Route::resource('subjects', SubjectController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::resource('class-sections', ClassSectionController::class)->only(['index', 'store', 'update', 'destroy']);

        // Enrollments: enroll a student in a section, drop or re-enroll
        Route::resource('enrollments', EnrollmentController::class)->only(['index', 'store', 'update']);

        // Enrollment periods: when each term's enrollment opens and closes
        Route::resource('enrollment-periods', EnrollmentPeriodController::class)->only(['index', 'store', 'update', 'destroy']);

        // Post, edit and delete announcements
        Route::resource('announcements', AnnouncementController::class)->only(['store', 'update', 'destroy']);
    });

    // Student only
    Route::middleware('role:student')->group(function () {
        // My Schedule and My Grades are two separate pages
        Route::get('/my-schedule', [MyRecordsController::class, 'schedule'])->name('my-schedule');
        Route::get('/my-grades', [MyRecordsController::class, 'grades'])->name('my-grades');

        // My Enrollment (2nd semester onward): request the subjects of one term, see the status and remarks
        Route::get('/my-enrollment', [SelfEnrollmentController::class, 'index'])->name('self-enrollments.index');
        Route::post('/my-enrollment', [SelfEnrollmentController::class, 'store'])->name('self-enrollments.store');
    });

    // Approval queue: dean -> president -> registrar (admin can do the registrar step)
    Route::middleware('role:dean,president,registrar,admin')->group(function () {
        Route::get('/approvals', [ApprovalController::class, 'index'])->name('approvals.index');
        Route::patch('/approvals/{enrollmentRequest}', [ApprovalController::class, 'update'])->name('approvals.update');
    });

    // Faculty only: see my own classes and encode grades
    Route::middleware('role:faculty')->group(function () {
        Route::get('/my-classes', [GradeController::class, 'index'])->name('my-classes');
        Route::put('/grades/{grade}', [GradeController::class, 'update'])->name('grades.update');
    });

    // Admin only: manage user accounts (list, create, delete)
    Route::middleware('role:admin')->group(function () {
        Route::resource('users', UserController::class)->only(['index', 'create', 'store', 'destroy']);
    });
});
// ---- JSON API used by the React frontend ----
use App\Http\Controllers\Api;

// Every URL here starts with /api (example: /api/students)
Route::prefix('api')->group(function () {
    // Open routes: no login needed
    Route::get('/me', [Api\AuthController::class, 'me']);          // who is logged in? (+ "home": their dashboard)
    Route::post('/login', [Api\AuthController::class, 'login']);   // the ONE login for every role
    Route::post('/forgot-password', [Api\AuthController::class, 'forgot'])->middleware('throttle:6,1');
    Route::post('/reset-password', [Api\AuthController::class, 'reset'])->middleware('throttle:6,1');

    // Routes that need a login
    Route::middleware('auth')->group(function () {
        Route::post('/logout', [Api\AuthController::class, 'logout']);
        Route::post('/password/change', [Api\AuthController::class, 'changePassword']);
        Route::get('/my-student', [Api\StudentController::class, 'mine']);   // a student's own record

        // Everyone logged in can read announcements (the database filters what each role sees)
        Route::get('/announcements', [Api\AnnouncementController::class, 'index'])->name('api.announcements.index');

        // Student only
        Route::middleware('role:student')->group(function () {
            // My Schedule and My Grades (two separate pages in React)
            Route::get('/my-schedule', [Api\MyRecordsController::class, 'schedule']);
            Route::get('/my-grades', [Api\MyRecordsController::class, 'grades']);

            // My Enrollment (2nd semester onward): request the subjects of one term, see the status and remarks
            Route::get('/self-enrollments', [Api\SelfEnrollmentController::class, 'index']);
            Route::get('/self-enrollments/sections', [Api\SelfEnrollmentController::class, 'sections']);
            Route::post('/self-enrollments', [Api\SelfEnrollmentController::class, 'store']);
        });

        // Approval queue: dean -> president -> registrar (admin can do the registrar step)
        Route::middleware('role:dean,president,registrar,admin')->group(function () {
            Route::get('/approvals', [Api\ApprovalController::class, 'index']);
            Route::patch('/approvals/{enrollmentRequest}', [Api\ApprovalController::class, 'update']);
        });

        // Faculty only: my classes and grade encoding
        Route::middleware('role:faculty')->group(function () {
            Route::get('/my-classes', [Api\GradeController::class, 'myClasses']);
            Route::get('/my-classes/{section}', [Api\GradeController::class, 'classList']);
            Route::put('/grades/{grade}', [Api\GradeController::class, 'update']);
        });

        // Admin and registrar only
        Route::middleware('role:admin,registrar')->group(function () {
            // apiResource() = index, store, show, update, destroy (JSON, no HTML forms)
            Route::apiResource('programs', Api\ProgramController::class)->names('api.programs');
            Route::apiResource('students', Api\StudentController::class)->names('api.students');
            Route::patch('/students/{student}/enroll', [Api\StudentController::class, 'enroll']);

            Route::apiResource('subjects', Api\SubjectController::class)->except('show')->names('api.subjects');
            Route::apiResource('class-sections', Api\ClassSectionController::class)->except('show')->names('api.class-sections');
            Route::get('/faculty', [Api\ClassSectionController::class, 'faculty']);
            Route::apiResource('enrollments', Api\EnrollmentController::class)->only(['index', 'store', 'update'])->names('api.enrollments');
            Route::apiResource('enrollment-periods', Api\EnrollmentPeriodController::class)->except('show')->names('api.enrollment-periods');
            Route::apiResource('announcements', Api\AnnouncementController::class)->only(['store', 'update', 'destroy'])->names('api.announcements');
        });

        // Admin only
        Route::middleware('role:admin')->apiResource('users', Api\UserController::class)->only(['index', 'store', 'destroy'])->names('api.users');
    });
});
