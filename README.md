# CCC Portal

**A Web-Based Integrated Student Information and Campus Services Portal for Calauan Community College**

Final project for **COMP 016 Web Development** and **COMP 018 Database Administration**
Polytechnic University of the Philippines, Calauan Campus (BSIT, 3rd year)

Authors: Francheska T. Lanip, Glayza D. Malan

---

## Table of Contents

1. [Overview](#1-overview)
2. [Features by Role](#2-features-by-role)
3. [Tech Stack](#3-tech-stack)
4. [How the System Works](#4-how-the-system-works)
5. [The Enrollment Flow](#5-the-enrollment-flow)
6. [Project Structure](#6-project-structure)
7. [Requirements](#7-requirements)
8. [Local Installation](#8-local-installation)
9. [Environments: Local, Testing, Production](#9-environments-local-testing-production)
10. [Test Accounts](#10-test-accounts)
11. [Roles and Access](#11-roles-and-access)
12. [Security](#12-security)
13. [Automated Tests (PHPUnit)](#13-automated-tests-phpunit)
14. [Database Design](#14-database-design)
15. [Database Administration](#15-database-administration)
16. [Screenshots](#16-screenshots)
17. [Known Limitations](#17-known-limitations)
18. [Troubleshooting](#18-troubleshooting)

---

## 1. Overview

The CCC Portal gives Calauan Community College one place for student records, class schedules,
enrollment, approvals and grades.

- The **registrar** manages programs, subjects, class sections, students and enrollment periods.
- **Students** request their subjects for a term. The request is approved by the **dean**, then the **president**, then recorded by the **registrar**.
- **Faculty** see their own classes and encode grades.
- The **admin** manages the user accounts.

The system has two parts that share one back-end:

- **back-end** (Laravel + PostgreSQL): business rules, authentication, database, Blade pages and a JSON API.
- **front-end** (React + Vite): a single-page app that uses the JSON API.

The most important rules are enforced **twice**: Laravel checks them first to show friendly messages,
and PostgreSQL checks them again with row-level security (RLS), constraints and triggers. So the rules
still hold if someone bypasses the application.

## 2. Features by Role

| Role | What they can do |
|------|------------------|
| **Student** | Sign in with the student number; dashboard; **My Schedule**; **My Grades**; **My Enrollment** (request the subjects of one term, see the status and remarks); announcements; change password |
| **Faculty** | **My Classes** (only their own sections); encode grades or mark INC; announcements |
| **Dean** | **Approvals**: recommend or reject pending enrollment requests |
| **President** | **Approvals**: approve or reject requests the dean recommended |
| **Registrar** | Students, programs, subjects, class sections (with schedule), enrollment periods, direct enrollment, drop / re-enroll, record approved requests, announcements |
| **Admin** | Everything the registrar can do, plus user accounts (faculty, registrar, admin, dean, president) |

Shared features:

- **One login page for every role.** Students type their **student number** (`CCC-YYYY-NNNN`); everyone else types their **email**. After login, each role goes to its own dashboard, and a role that opens another role's page gets **403**. Wrong credentials always show the same message.
- Password recovery by email:
  1. The first *Forgot password* request of a new account emails its login credentials (accounts made by the registrar or admin start with a random password nobody knows).
  2. Later requests email a **6-digit code**: stored hashed, expires in 15 minutes, 5 attempts, single use.
  3. The answer is the same whether or not the email exists, so nobody can find out which emails are registered.
  4. The seeded test accounts already count as "credentials sent", so they get a code on the first request.
- Change password after login.
- Announcements for everyone, for students only, or for faculty only. The database shows each role only its own.

## 3. Tech Stack

| Layer | Technology |
|-------|-----------|
| Back-end | Laravel 13 (PHP 8.3) |
| Database | PostgreSQL 17 (local), Supabase PostgreSQL (production) |
| Front-end | React 19, Vite 8, react-router-dom 7, plain CSS |
| Authentication | Laravel session cookie + CSRF token |
| Tests | PHPUnit (83 tests) on a separate PostgreSQL test database |
| Development mail | Mailpit (SMTP port 1025, inbox at http://localhost:8025) |

## 4. How the System Works

There are two "front doors" into the same back-end. Both use the same routes file, middleware, models and database.

```
Browser
  |-- Blade pages   http://localhost:8000   (served by Laravel)
  |-- React app     http://localhost:5173   (Vite dev server)
          |  /api/*  (Vite proxy)
          v
      Laravel  http://127.0.0.1:8000
          |
          v
      PostgreSQL (connected as the limited role ccc_app)
```

### 4.1 The MVC request flow

Every request follows: **route -> middleware -> controller -> model -> view (Blade) or JSON (React)**.

Example: the registrar adds a student in React.

| Step | Where | What happens |
|------|-------|--------------|
| 1. Route | `routes/web.php` | `POST /api/students` is inside `Route::prefix('api')`, `middleware('auth')` and `middleware('role:admin,registrar')` |
| 2. Middleware | `auth`, `VerifyCsrfToken`, `SetDatabaseUser`, `RoleMiddleware` | Must be logged in; CSRF token must match; PostgreSQL is told who is logged in (`app.user_id`, `app.role`); the role must be admin or registrar, otherwise **403** |
| 3. Controller | `Api\StudentController@store` | Validates the input (`rules()`), then creates the `User` and the `Student` in **one transaction** |
| 4. Model | `User`, `Student` | Eloquent saves the rows; `$fillable` blocks mass assignment of other columns |
| 5. Database | PostgreSQL | RLS checks the role; the trigger `students_user_role_check` checks that the account is a student |
| 6. Response | JSON | `201 Created` with the new student; React updates the list |

The Blade version is the same flow through `StudentController@store`, answering with a redirect and a Blade view.

### 4.2 Shared code (DRY)

The Blade controllers and the `Api` controllers are separate (one answers with HTML, the other with JSON),
but the main business logic is written once in `app/Support/`:

| Class | Used for |
|-------|----------|
| `EnrollmentFlow` | Submitting a request, the approval steps, direct enrollment by the registrar, friendly error messages |
| `EnrollmentPeriods` | Validation and saving of enrollment periods |
| `StudentRecords` | A student's schedule and grades |
| `PasswordRecovery`, `Credentials` | Forgot password, random passwords, emails |
| `Rls` | Pre-login lookups in the read-only `system` context |

### 4.3 React and the API

- `src/csrf.js` (`api()`) first calls `/api/me` to get the `XSRF-TOKEN` cookie, sends it back in the `X-XSRF-TOKEN` header, retries once on a 419 and clears the stored user on a 401.
- Vite proxies `/api` to Laravel, so the browser sees one origin and the session cookie works.
- `Layout.jsx` shows each role only its own menu. This is only for convenience: the real block is the 403 from `RoleMiddleware`.

## 5. The Enrollment Flow

Enrollment is **per term**: one request holds all the subjects a student wants for one school year and semester.

```mermaid
flowchart LR
    S[Student submits request] -->|pending| D[Dean]
    D -->|recommend: dean_recommended| P[President]
    P -->|approve: approved| R[Registrar / Admin]
    R -->|record: enrolled| E[Official enrollment]
    D -->|reject + remark| X[rejected]
    P -->|reject + remark| X
    R -->|reject + remark| X
    X -.->|student may send a new request| S
```

- **Tables:** `enrollment_requests` holds the request and its approval history (who, when, remarks). `enrollments` holds one row per subject (class section) in the request.
- **Enrolled:** when the registrar records a request, all its subjects become `enrolled` and each gets an empty grade row (trigger).
- **Rejected:** a rejection at any step needs a remark, and all subjects of the request are rejected too.

Rules (checked by Laravel and again by the database):

| Rule | Database check |
|------|----------------|
| Only while the enrollment period of that term is open (Philippine date) | `enrollment_requests_step_check` + `enrollment_is_open()` |
| Each role can only do its own step, in order (no skipping) | `enrollment_requests_step_check` + RLS update policies |
| One open request per student per term | partial unique index `enrollment_requests_one_per_term` |
| All subjects in the same term, from the student's own program | `enrollments_row_check` (term), Laravel (program) |
| A sent request cannot get more subjects | `enrollments_row_check` |
| Total units <= the student's maximum (default 23, set per student, 1 to 40) | `enrollments_unit_limit_check` |
| No two classes at the same time | `enrollments_student_schedule_check` |
| A full section refuses more students | `enrollments_capacity_check` |
| First-year, first-semester students are enrolled directly by the registrar | Laravel (`EnrollmentFlow::registrarOnly`) |

The registrar can also enroll a student directly (official right away), even while the period is closed,
and can drop or re-enroll a subject. A dropped subject leaves the schedule but stays in My Grades with the remark "Dropped".

## 6. Project Structure

```
ccc-portal/
|-- README.md
|-- docs/                  ERD and screenshots
|-- back-end/              Laravel
|   |-- app/
|   |   |-- Http/Controllers/        Blade controllers
|   |   |-- Http/Controllers/Api/    JSON controllers for React
|   |   |-- Http/Middleware/         RoleMiddleware, SetDatabaseUser
|   |   |-- Models/                  Eloquent models
|   |   `-- Support/                 Shared logic (EnrollmentFlow, Rls, ...)
|   |-- database/
|   |   |-- migrations/              Tables, constraints, triggers, RLS policies, grants
|   |   |-- seeders/                 Test data
|   |   |-- proofs/                  SQL proofs for the defense (RLS, policies, EXPLAIN, counts)
|   |   |-- roles.sql                Database roles (local)
|   |   `-- supabase-roles.sql       Database roles (Supabase)
|   |-- resources/views/             Blade pages
|   |-- routes/web.php               All web and /api routes
|   |-- tests/                       PHPUnit tests
|   |-- backup.bat                   Backup (local)
|   |-- restore.bat                  Restore proof (local)
|   `-- backup_supabase.bat          Backup + restore proof (production)
`-- front-end/             React
    `-- src/               pages/, components/Layout.jsx, csrf.js
```

## 7. Requirements

- PHP 8.3 or newer with the `pdo_pgsql` extension
- Composer 2
- Node.js 20 or newer and npm
- PostgreSQL 17 (with `psql`, `pg_dump`, `pg_restore`; pgAdmin is optional)
- Mailpit (to read the password emails locally)
- Git

## 8. Local Installation

### 8.1 Get the code

```
git clone https://github.com/FrancheskaLanip/ccc-portal.git
cd ccc-portal
```

### 8.2 Create the databases

In `psql` (or pgAdmin) as `postgres`:

```sql
CREATE DATABASE ccc_portal;        -- the app
CREATE DATABASE ccc_portal_test;   -- the automated tests
```

### 8.3 Create the database roles

Run `back-end/database/roles.sql` against `ccc_portal`. It creates:

- `ccc_app`: the role the web app uses (SELECT, INSERT, UPDATE, DELETE; cannot create or drop tables)
- `ccc_readonly`: SELECT only

Set your own passwords:

```sql
ALTER ROLE ccc_app PASSWORD 'choose-a-password';
ALTER ROLE ccc_readonly PASSWORD 'choose-another-password';
```

Create the roles **before** migrating: the migrations only grant rights to roles that already exist.

### 8.4 Back-end

```
cd back-end
composer install
copy .env.example .env
php artisan key:generate
```

In `back-end/.env`, fill in:

```
DB_USERNAME=ccc_app
DB_PASSWORD=the-ccc_app-password
DB_ADMIN_USERNAME=postgres
DB_ADMIN_PASSWORD=your-postgres-password
```

Build the tables and the test data with the **owner** connection:

```
php artisan migrate:fresh --seed --database=pgsql_admin
```

> Always add `--database=pgsql_admin` to migrate and seed commands. The app itself runs as `ccc_app` (see [15.2](#152-why-two-connections)).

### 8.5 Mail, back-end and front-end

1. Start **Mailpit**. Emails appear at http://localhost:8025.
2. Start Laravel: `php artisan serve`. The Blade version is at http://localhost:8000.
3. In a second terminal:
   ```
   cd front-end
   npm install
   npm run dev
   ```
   The React version is at http://localhost:5173. Keep `php artisan serve` running.

## 9. Environments: Local, Testing, Production

The same code and the same migrations run in three environments. Only the `.env` file changes.

| Environment | Settings file | Database | Used for |
|-------------|---------------|----------|----------|
| Local | `.env` (from `.env.example`) | `ccc_portal` on your PC | Development |
| Testing | `.env.testing` + `phpunit.xml` | `ccc_portal_test` on your PC | PHPUnit |
| Production | `.env.production` (from `.env.production.example`) | Supabase (`postgres`) | Live system |

The real `.env` files contain passwords and are **git-ignored**. Only the `.example` files are committed.

Laravel loads `.env.<name>` with the `--env` option:

```
php artisan migrate:status --database=pgsql_admin                    # local
php artisan migrate:status --database=pgsql_admin --env=production   # Supabase
```

### 9.1 Production settings

| Setting | Local | Production | Why |
|---------|-------|------------|-----|
| `APP_ENV` / `APP_DEBUG` | `local` / `true` | `production` / `false` | Debug pages show code and settings; never in production |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `5432` | Supabase **session pooler** / `5432` | See below |
| `DB_USERNAME` | `ccc_app` | `ccc_app.<project-ref>` | The Supabase pooler adds the project ref to the user name |
| `DB_SSLMODE` | `prefer` | `require` | The connection to Supabase goes over the internet, so it must be encrypted |
| `MAIL_MAILER` | `smtp` (Mailpit) | `log` | No real emails for this school project; switching to a real SMTP provider is only a `.env` change |
| `LOG_LEVEL` | `debug` | `error` | Less noise, no sensitive details in the log |

**Why the session pooler (port 5432) and not the transaction pooler (port 6543)?**
`SetDatabaseUser` saves `app.user_id` and `app.role` on the database **session**. The transaction pooler can
give the next query a different server connection, so RLS could see the settings of another user.
The session pooler keeps one connection for the whole session.

### 9.2 Setting up Supabase (first time)

1. In the Supabase **SQL Editor**, run `back-end/database/supabase-roles.sql`. Type the two passwords in the editor; never save them in the file. Run it **before** the first migration.
2. Create `back-end/.env.production` from `.env.production.example` and fill in the host, project ref and passwords from Supabase (**Connect -> Session pooler**).
3. Generate the production key: `php artisan key:generate --env=production`
4. Migrate and seed Supabase:
   ```
   php artisan migrate:fresh --seed --database=pgsql_admin --env=production
   ```
5. Check that the app connects as the limited role:
   ```
   php artisan tinker --env=production
   >>> DB::select('select current_user');   // ccc_app
   ```

The migration `revoke_supabase_api_access_from_public_schema` removes the rights that Supabase gives its
REST API roles (`anon`, `authenticated`) on our tables. Our app does not use the Supabase API, and some tables
(`users` with password hashes, `sessions`) have no RLS, so that API would be a back door.

## 10. Test Accounts

All seeded accounts use the password `password`.

| Role | Login (same login page for all) |
|------|-------|
| Admin | `admin@ccc.test` |
| Registrar | `registrar@ccc.test` |
| Dean | `dean@ccc.test` |
| President | `president@ccc.test` |
| Faculty | `faculty@ccc.test` |
| Faculty (second) | `faculty2@ccc.test` |
| Student (Juan Dela Cruz, BSPA) | `CCC-2026-0001` (or `student@ccc.test`) |
| Student (Maria Santos, BSM) | `CCC-2026-0002` (or `student2@ccc.test`) |

Seed data: two programs (BSPA, BSM), subjects and class sections for the 1st and 2nd semester of 2026-2027,
both students enrolled in the 1st semester (by the registrar), sample grades and announcements.
The 2nd semester enrollment period opens on **Dec 20** and closes on **Jan 5**. Before that, students see
"Enrollment is not yet open". The registrar can change the period on the Enrollment Periods page.

Change these passwords before any real use.

## 11. Roles and Access

| Area | Student | Faculty | Dean | President | Registrar | Admin |
|------|:------:|:------:|:----:|:---------:|:--------:|:----:|
| Dashboard, announcements, change password | yes | yes | yes | yes | yes | yes |
| My Schedule, My Grades, My Enrollment | yes | | | | | |
| My Classes, encode grades | | yes | | | | |
| Approvals queue | | | pending | dean recommended | approved | approved |
| Students, programs, subjects, class sections | | | | | yes | yes |
| Enrollments, enrollment periods, post announcements | | | | | yes | yes |
| User accounts | | | | | | yes |

Enforced in three layers:

1. **`RoleMiddleware`** (`role:...` on the routes) returns **403** for any other role.
2. **Controllers** check ownership, for example a faculty can only open their own section.
3. **PostgreSQL RLS** decides which rows each role may read or change (see [15.3](#153-row-level-security-rls)).

Who creates which account:

- The **registrar** adds students. The login (role `student`) and the student record are created together in one transaction.
- The **admin** creates faculty, registrar, admin, dean and president accounts.
- New accounts get a random password nobody knows; the person uses *Forgot password* to get in.
- A faculty who still handles class sections cannot be deleted (friendly message; the database also refuses it).

## 12. Security

| Threat / topic | How it is handled |
|----------------|-------------------|
| **CSRF** | Every state-changing request needs a token: `@csrf` in Blade forms; `XSRF-TOKEN` cookie + `X-XSRF-TOKEN` header in React |
| **XSS** | Output is escaped: Blade `{{ }}` and React escape values automatically. No `dangerouslySetInnerHTML`. The one `{!! !!}` (announcement body, to keep line breaks) is `{!! nl2br(e($body)) !!}`: `e()` escapes the text **first**, then `nl2br` only adds `<br>` tags, so no user HTML can run |
| **SQL injection** | Eloquent and the query builder use bound parameters. No user input is put into raw SQL |
| **Mass assignment** | Models use `$fillable`. `role` is not fillable, so it is always set in code; approval columns are filled by triggers, not by the request |
| **Authentication** | Passwords hashed with bcrypt; new session id after login (session fixation); same error for unknown login and wrong password |
| **Authorization** | `RoleMiddleware` on every protected route, ownership checks in controllers, and RLS in the database |
| **Brute force** | `throttle:6,1` on the password recovery routes |
| **User enumeration** | Same response for existing and non-existing emails |
| **Reset codes** | Hashed, expire in 15 minutes, 5 attempts, single use |
| **Database privileges** | The app runs as `ccc_app` (no DDL, no RLS bypass); `ccc_readonly` can only read |
| **Secrets** | `.env` files are git-ignored; backup scripts ask for the password or read it from `.env`, never store it |
| **Production** | `APP_DEBUG=false`, SSL required, Supabase API access revoked |

## 13. Automated Tests (PHPUnit)

**83 tests, 598 assertions** (79 feature tests in 9 files and 4 unit tests), all passing.

### 13.1 How the tests are set up

- They use the separate database **`ccc_portal_test`** (`phpunit.xml` and `.env.testing`). `TestCase` refuses to run on any database whose name does not end in `_test`.
- The test database is migrated and seeded **once** by the owner:
  ```
  php artisan migrate:fresh --seed --database=pgsql_admin --env=testing
  ```
- The tests connect as **`ccc_app`**, not the owner, so RLS policies and triggers are tested for real.
- `DatabaseTransactions`: every test runs inside a transaction that is rolled back, so every test starts from the same seed data.

Run them:

```
php artisan test
```

### 13.2 What the tests cover

| File | Type | What it proves |
|------|------|----------------|
| `Unit/ClassSectionScheduleTest` | Unit | Model helpers (schedule text, TBA, labels) and that approval columns are not mass assignable. No database, no HTTP |
| `Feature/LoginGateTest` | Feature | One login page and one API login for every role; each role lands on its own dashboard and gets 403 on the others; the old dashboard URL redirects; after logout the dashboard is closed; wrong credentials always show the same message |
| `Feature/ProgramCrudTest` | Feature | **CRUD entity 1**: create, read, update, delete; validation (missing, duplicate); a program with students cannot be deleted; only staff; guests blocked |
| `Feature/StudentCrudTest` | Feature | **CRUD entity 2**; validation of the student number and duplicates; **mass assignment cannot make an admin**; RLS: a student reads only their own row |
| `Feature/UserManagementTest` | Feature | Admin creates dean/president accounts; invalid roles rejected; a faculty with sections or your own account cannot be deleted |
| `Feature/AccessControlTest` | Feature | 403 on other faculty's sections (web and API); students cannot see each other's rows or requests; each role only reaches its own pages |
| `Feature/ApprovalFlowTest` | Feature | The full flow in order; no role can skip a step (also **directly in the database**); rejection needs a remark; one open request per term; each queue shows only its own step |
| `Feature/EnrollmentPeriodTest` | Feature | Requests refused while closed (also by the database); registrar manages periods and can still enroll directly |
| `Feature/EnrollmentRulesTest` | Feature | Same term only; no duplicates; full sections; schedule conflicts; unit limit (also in the database); own program only; first-year first-semester rule |
| `Feature/MyRecordsTest` | Feature | Schedule sorted by day and time; dropped classes; grades and remarks; only students; pending requests not on the schedule |

A **unit test** checks one class or function alone (no database, no HTTP). A **feature test** sends a real
request through routes, middleware, controllers and the database.

## 14. Database Design

### 14.1 ER diagram

```mermaid
erDiagram
    users ||--o| students : "has one (student accounts)"
    users ||--o| password_reset_codes : "has one"
    users ||--o{ class_sections : "teaches (faculty_id)"
    users ||--o{ announcements : "posts (posted_by)"
    users ||--o{ grades : "encodes (encoded_by)"
    programs ||--o{ students : "has many"
    programs ||--o{ program_subject : ""
    subjects ||--o{ program_subject : ""
    subjects ||--o{ class_sections : "offered as"
    students ||--o{ enrollment_requests : "sends"
    students ||--o{ enrollments : "has"
    enrollment_requests ||--o{ enrollments : "contains subjects"
    class_sections ||--o{ enrollments : "has"
    enrollments ||--o| grades : "has one"

    users {
        bigint id PK
        string name
        string email UK
        string password
        string role "CHECK: 6 roles"
        timestamp credentials_sent_at
    }
    students {
        bigint id PK
        bigint user_id FK,UK
        bigint program_id FK
        string student_number UK
        string first_name
        string last_name
        smallint year_level
        string section
        string contact_number
        string enrollment_status
        smallint max_units "CHECK 1-40"
    }
    programs {
        bigint id PK
        string code UK
        string name
    }
    subjects {
        bigint id PK
        string code UK
        string title
        smallint units "CHECK 1-6"
    }
    program_subject {
        bigint id PK
        bigint program_id FK
        bigint subject_id FK
        smallint year_level
    }
    class_sections {
        bigint id PK
        bigint subject_id FK
        bigint faculty_id FK
        string section_name
        string school_year
        string semester "CHECK"
        smallint max_students "CHECK > 0"
        string day "CHECK"
        time start_time
        time end_time
        string room
    }
    enrollment_periods {
        bigint id PK
        string school_year
        string semester
        date opens_on
        date closes_on
    }
    enrollment_requests {
        bigint id PK
        bigint student_id FK
        string school_year
        string semester
        string status "CHECK"
        timestamp submitted_at
        bigint dean_by FK
        bigint president_by FK
        bigint recorded_by FK
        bigint rejected_by FK
        string remarks
    }
    enrollments {
        bigint id PK
        bigint student_id FK
        bigint class_section_id FK
        bigint enrollment_request_id FK
        string status "CHECK"
        timestamp enrolled_at
    }
    grades {
        bigint id PK
        bigint enrollment_id FK,UK
        decimal grade "CHECK 1.00-5.00"
        string remarks "CHECK"
        bigint encoded_by FK
        timestamp encoded_at
    }
    announcements {
        bigint id PK
        string title
        text body
        string audience "CHECK"
        bigint posted_by FK
    }
    password_reset_codes {
        bigint id PK
        bigint user_id FK,UK
        string code_hash
        timestamp expires_at
        smallint attempts
    }
```

GitHub draws this diagram automatically. The approval columns of `enrollment_requests` also have a `*_at`
time for each step (`dean_at`, `president_at`, `recorded_at`, `rejected_at`). Every table also has `created_at`
and `updated_at`. Default Laravel tables (`sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`,
`failed_jobs`, `migrations`, `password_reset_tokens`) are not shown. The full column list is in the migrations,
which are the source of truth.

### 14.2 Tables

| Table | Purpose |
|-------|---------|
| `users` | Every login account and its role |
| `students` | Student records (one per student account) |
| `programs` | Degree programs (BSPA, BSM) |
| `subjects` | Course catalog |
| `program_subject` | Many-to-many: which subjects belong to which program |
| `class_sections` | A subject offered in one term, with faculty, seats and schedule |
| `enrollment_periods` | When enrollment for each term opens and closes |
| `enrollment_requests` | One student's request for one term, with the approval history |
| `enrollments` | One subject (class section) inside a request |
| `grades` | The grade of one official enrollment |
| `announcements` | Posts for all, students or faculty |
| `password_reset_codes` | One-time recovery codes (hashed) |

### 14.3 Keys and relationships

- Every table uses a surrogate `id` (bigserial) as primary key. Natural keys such as `student_number`, `email` and subject `code` are kept `UNIQUE`. Foreign keys use `id` because it is short and never changes.
- `users` 1 to 0..1 `students`; `programs` 1 to many `students`; `programs` many to many `subjects` (pivot `program_subject`).
- `subjects` 1 to many `class_sections`; a faculty (`users`) 1 to many `class_sections`.
- `students` 1 to many `enrollment_requests`; a request 1 to many `enrollments`; `enrollments` 1 to 0..1 `grades`.
- Delete rules:
  - **Cascade:** a user's student row; a student's requests and enrollments; an enrollment's grade.
  - **Restrict:** a program with students, a subject with sections, a section with enrollments, a faculty with sections.
  - **Set null:** who posted an announcement, who encoded a grade, who did an approval step.

### 14.4 Normalization

- **1NF:** every column holds one value; no repeating groups (subjects of a request are rows in `enrollments`, not a list in one column).
- **2NF / 3NF:** program details live in `programs`, subject details in `subjects`, login details in `users`. Every non-key column depends only on its own table's key.
- Splitting `enrollment_requests` from `enrollments` keeps the approval history (who, when, remarks) in one place per term instead of repeating it on every subject row.

### 14.5 Constraints

| Constraint | Rule |
|------------|------|
| `users_role_check` | role is student, faculty, registrar, admin, dean or president |
| `subjects_units_check` | units between 1 and 6 |
| `class_sections_semester_check`, `_day_check`, `_time_check`, `_max_check` | valid semester and day; end time after start time; seats > 0 |
| `students_max_units_check` | max units between 1 and 40 |
| `enrollment_requests_status_check` | pending, dean_recommended, approved, enrolled, rejected |
| `enrollment_requests_rejected_remarks_check` | a rejected request must have a remark |
| `enrollments_status_check` | pending, enrolled, rejected, dropped |
| `grades_grade_check`, `grades_remarks_check` | grade 1.00 to 5.00; remarks Passed, Failed, INC or Dropped |
| `announcements_audience_check` | all, student or faculty |
| Enrollment periods | `closes_on >= opens_on`; one period per term (UNIQUE); **no two periods overlap** (`EXCLUDE USING gist` on the date range) |
| Unique indexes | one open request per student per term; a student cannot take the same section twice (rejected rows ignored) |

### 14.6 Indexes

Besides primary keys and unique constraints:

| Index | Supports |
|-------|----------|
| `students.program_id`, `students.last_name` | Students of a program; the list sorted by last name |
| `program_subject.subject_id` | Programs of a subject |
| `class_sections.faculty_id` | My Classes |
| `enrollments.student_id`, `.class_section_id`, `.enrollment_request_id`, `.status` | My Schedule / Grades, class lists, subjects of a request, queues |
| `enrollment_requests.status` | Each approval queue lists one status |
| `announcements.created_at` | Newest first |

`database/proofs/explain.sql` shows with `EXPLAIN ANALYZE` that the main queries use these indexes. With only a
few rows PostgreSQL may prefer a Seq Scan (it is cheaper), so the script turns `enable_seqscan` off to show the index plan.

### 14.7 Triggers (11)

| Trigger | Table | Rule |
|---------|-------|------|
| `students_user_role_check` | students | The linked account must have the role `student` |
| `class_sections_faculty_check` | class_sections | The faculty must be a faculty account |
| `class_sections_schedule_check` | class_sections | No faculty or room in two classes at the same time |
| `enrollment_requests_step_check` | enrollment_requests | Right role, right order, period open; stamps who and when |
| `enrollment_requests_cascade` | enrollment_requests | Subjects follow their request (enrolled / rejected) |
| `enrollments_row_check` | enrollments | Same student and term as the request; no subjects added after sending |
| `enrollments_unit_limit_check` | enrollments | Total units <= `students.max_units` |
| `enrollments_student_schedule_check` | enrollments | A student cannot have two classes at the same time |
| `enrollments_capacity_check` | enrollments | A full section refuses more students |
| `enrollments_create_grade` | enrollments | An empty grade row for every official enrollment |
| `grades_set_remarks` | grades | Remarks follow the grade (3.00 or better = Passed); INC and Dropped are kept |

## 15. Database Administration

### 15.1 Roles and privileges

| Role | Privileges | Used for |
|------|-----------|----------|
| `postgres` (owner) | Owns the tables | Migrations, seeding, backups |
| `ccc_app` | SELECT, INSERT, UPDATE, DELETE, sequences, EXECUTE on our functions. No DDL, no RLS bypass | The running web app and the tests |
| `ccc_readonly` | SELECT only | Reports, checking data safely |

Role scripts: `database/roles.sql` (local) and `database/supabase-roles.sql` (Supabase). Every migration also
grants the rights its new tables need, so `ccc_app` keeps working after each migration.

```sql
-- as ccc_readonly
SELECT count(*) FROM students;   -- works
DELETE FROM students;            -- ERROR: permission denied for table students
```

### 15.2 Why two connections

| Connection | User | Used by |
|------------|------|---------|
| `pgsql` (default) | `ccc_app` | The app and the tests |
| `pgsql_admin` | `postgres` (owner) | `migrate` and `db:seed` only |

The owner bypasses RLS. If the app connected as the owner, every policy would silently do nothing. Running the
app as `ccc_app` makes the policies real. Migrations need owner rights (create tables, policies, triggers), so
they use `pgsql_admin`.

### 15.3 Row-level security (RLS)

RLS makes PostgreSQL itself decide which rows a user may read or change, so the rule holds even if the
application has a bug.

**How Laravel tells PostgreSQL who is logged in**

1. The `SetDatabaseUser` middleware runs on every web request and sets two session settings: `app.user_id` and `app.role` (empty for guests).
2. The policies read them with `current_setting('app.role', true)`.
3. Lookups **before** login (student number -> account, forgot password) run inside `Rls::asSystem()`, which sets the role to `system` (read only on `students`) and restores it afterwards.
4. `app_student_id()` returns the logged-in student's `students.id`. It is `SECURITY DEFINER` so it can read `students` without going through that table's own policies (otherwise the policies would call each other in a loop).

**RLS is enabled on 6 tables (31 policies):**

| Table | Who sees / changes what |
|-------|-------------------------|
| `students` | Admin/registrar: all. Student: own row. Faculty: students enrolled in their own sections. Dean/president: all (to see who sent a request). `system`: read only. `ccc_readonly`: read |
| `enrollment_requests` | Student: read and create own, only as `pending`. Dean: read all, update `pending` -> recommended / rejected. President: read all, update `dean_recommended` -> approved / rejected. Admin/registrar: all |
| `enrollments` | Admin/registrar: all. Student: read own rows, add own rows only as `pending`. Dean/president: read all (to review requests). Faculty: only official rows (enrolled / dropped) of their own sections |
| `grades` | Admin/registrar: all. Student: own grades. Faculty: read and update grades of their own sections only |
| `announcements` | Admin/registrar: all. Everyone else: only `all` or their own role |
| `enrollment_periods` | Everyone: read (dates are not secret). Admin/registrar: change |

`ccc_readonly` has a read-all policy on each of these tables (on `enrollment_periods` everyone may read anyway).

Tables without RLS: `users`, `sessions`, `password_reset_codes` (needed before login), the catalog tables
(`programs`, `subjects`, `program_subject`, `class_sections`) and the Laravel system tables. On Supabase they
are protected by revoking the API roles' rights (see [9.2](#92-setting-up-supabase-first-time)).

**Proof scripts** (`database/proofs/`):

| File | Shows |
|------|-------|
| `rls_demo.sql` | The same query returns different rows for Juan, Maria and the registrar (runs as `ccc_app`, rolled back) |
| `policies.sql` | Which tables have RLS on, and every policy |
| `explain.sql` | Index use with `EXPLAIN ANALYZE` |
| `counts.sql` | Row counts of every table plus the number of policies and triggers (used to compare after a restore) |

### 15.4 Migrations

- 31 migrations build everything: tables, constraints, indexes, triggers, RLS policies and grants. Each has a `down()` to undo it.
- The same migrations run on local, testing and production. On Supabase they were applied in three batches as the system grew, without rebuilding the database.

```
php artisan migrate --database=pgsql_admin                        # apply new migrations (local)
php artisan migrate --database=pgsql_admin --env=production       # apply new migrations (Supabase)
php artisan migrate:status --database=pgsql_admin                 # what has run
php artisan migrate:fresh --seed --database=pgsql_admin           # rebuild local from zero (deletes data)
```

### 15.5 Backup and restore

All scripts run as the **owner**, because a dump made by `ccc_app` would miss the rows RLS hides.
No password is saved in any script: they either ask for it (hidden input) or read it from the git-ignored
`.env.production`. Backups are saved in `back-end/backups/`, which is git-ignored because it contains real data.

| Script | What it does |
|--------|--------------|
| `backup.bat` | Dumps the local `ccc_portal` database to `backups\ccc_portal_<date>_<time>.dump` (custom format) |
| `restore.bat` | Restores the newest backup (or a given file) into a **separate** database `ccc_restore_test`, then compares the row counts of every table and the number of policies and triggers with `ccc_portal`. It never changes the real database |
| `backup_supabase.bat` | Dumps the `public` schema from Supabase, restores it into a local `ccc_restore_supabase`, and compares the counts with the live Supabase database |

```
backup.bat
restore.bat
backup_supabase.bat
```

**Result:** every table, the 31 policies and the 11 triggers match, both for the local backup and for the
Supabase backup ("counts MATCH"). See the screenshots in [16](#16-screenshots).

Notes:

- During a Supabase restore, `schema "public" already exists` is harmless: the local database already has a `public` schema.
- Why restore into a separate database? To prove the backup works without risking the real data.
- Why the custom format (`-F c`)? It is compressed, and `pg_restore` can restore everything or only selected tables.

### 15.6 Laravel connection settings

| Setting | Where | Local value |
|---------|-------|-------------|
| Driver | `.env` | `DB_CONNECTION=pgsql` |
| Host / port / database | `.env` | `127.0.0.1` / `5432` / `ccc_portal` |
| App user | `.env` | `DB_USERNAME=ccc_app` |
| Owner (migrations) | `.env` | `DB_ADMIN_USERNAME=postgres` |
| Connections | `config/database.php` | `pgsql` (app), `pgsql_admin` (migrations) |

```
php artisan tinker
>>> DB::select('select current_user');   // ccc_app
```

## 16. Screenshots

> Image files are in `docs/screenshots/`.

### React app

| | |
|---|---|
| ![Login (one page for every role)](docs/screenshots/react-login.png) Login (one page for every role) | ![Forgot password](docs/screenshots/react-forgot-password.png) Forgot password |
| ![Student dashboard](docs/screenshots/react-dashboard-student.png) Student dashboard | ![Faculty dashboard](docs/screenshots/react-dashboard-faculty.png) Faculty dashboard |
| ![Dean dashboard](docs/screenshots/react-dashboard-dean.png) Dean dashboard | ![President dashboard](docs/screenshots/react-dashboard-president.png) President dashboard |
| ![Registrar dashboard](docs/screenshots/react-dashboard-registrar.png) Registrar dashboard | ![Admin dashboard](docs/screenshots/react-dashboard-admin.png) Admin dashboard |
| ![My Schedule (student)](docs/screenshots/react-my-schedule.png) My Schedule (student) | ![My Grades (student)](docs/screenshots/react-my-grades.png) My Grades (student) |
| ![My Enrollment (student)](docs/screenshots/react-my-enrollment.png) My Enrollment (student) | ![My Classes (faculty)](docs/screenshots/react-my-classes.png) My Classes (faculty) |
| ![Announcements (student)](docs/screenshots/react-announcements-student.png) Announcements (student) | ![Announcements (registrar)](docs/screenshots/react-announcements-registrar.png) Announcements (registrar) |
| ![Students](docs/screenshots/react-students.png) Students | ![Programs](docs/screenshots/react-programs.png) Programs |
| ![Subjects](docs/screenshots/react-subjects.png) Subjects | ![Class Sections](docs/screenshots/react-class-sections.png) Class Sections |
| ![Enrollments (registrar)](docs/screenshots/react-enrollments.png) Enrollments (registrar) | ![Approvals (dean)](docs/screenshots/react-approvals-dean.png) Approvals (dean) |
| ![Approvals (president)](docs/screenshots/react-approvals-president.png) Approvals (president) | ![Users (admin only)](docs/screenshots/react-users.png) Users (admin only) |
| ![Change password](docs/screenshots/react-change-password.png) Change password |  |

### Database administration

| | |
|---|---|
| ![Table structure](docs/screenshots/db-describe-students.png) `\d students`: indexes, trigger, RLS | ![EXPLAIN](docs/screenshots/db-explain.png) Index use with EXPLAIN ANALYZE |
| ![Policies](docs/screenshots/db-pg-policies.png) RLS policies | ![RLS proof](docs/screenshots/db-rls-proof.png) RLS: each user sees only their rows |
| ![Trigger](docs/screenshots/db-trigger-error.png) A trigger refuses invalid data | ![Read-only](docs/screenshots/db-readonly-denied.png) Read-only role: DELETE denied |
| ![Restore local](docs/screenshots/db-restore-counts.png) Local restore: counts match | ![Restore Supabase](docs/screenshots/db-restore-supabase.png) Supabase restore: counts match |

## 17. Known Limitations

- No file uploads and no Supabase Storage buckets: the system only stores text data, so neither was needed.
- Production mail is written to the log (`MAIL_MAILER=log`). Real emails only need an SMTP provider in `.env.production`.
- Backups are run by hand; there is no scheduled backup.
- The RLS identity comes from the application (session settings), not from one database role per person. This is a common design for web apps, and it is why the app must use the Supabase **session** pooler.
- Blade and API controllers are separate, so some validation rules exist in both. The enrollment logic is shared in `app/Support/`.
- The program check for a student's subjects is done in Laravel only (the database checks the term, units, schedule and seats).

## 18. Troubleshooting

| Problem | Cause and fix |
|---------|---------------|
| **419 Page Expired** | CSRF token missing or old. Refresh the page; for React, make sure `/api` goes through the Vite proxy |
| **`permission denied for table ...`** | `ccc_app` lacks rights. Create the roles **before** migrating, then run `php artisan migrate:fresh --seed --database=pgsql_admin` |
| **Lists are empty but data exists** | The app is not running as `ccc_app` with `SetDatabaseUser` working. Check `DB_USERNAME`, then `php artisan optimize:clear` |
| **Everything visible to every role** | The app is connected as the owner, which bypasses RLS. Set `DB_USERNAME=ccc_app` |
| **Tests fail with `must be owner of table`** | A test uses `RefreshDatabase`. Our tests rely on `DatabaseTransactions` in `TestCase`; migrate the test database once with `--env=testing --database=pgsql_admin` |
| **`Tests must use a *_test database`** | `phpunit.xml` / `.env.testing` point to the wrong database. Use `ccc_portal_test` |
| **"Enrollment is not yet open"** | The period for that term is not open today. The registrar changes it on Enrollment Periods |
| **React cannot reach the API** | `php artisan serve` is not running, or port 8000 is used by something else |
| **No email arrives** | Start Mailpit and open http://localhost:8025; check `MAIL_HOST=127.0.0.1`, `MAIL_PORT=1025` |
| **Restore has fewer rows** | The dump was made as `ccc_app`. Back up as the owner (the scripts already do) |
| **Production: users see each other's data** | The app uses the Supabase transaction pooler (6543). Use the session pooler (5432) |
| **`could not find driver`** | Enable `pdo_pgsql` in `php.ini` |