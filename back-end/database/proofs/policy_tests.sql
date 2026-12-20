-- PROOF: one ALLOWED test and one DENIED test for each key RLS policy.
-- Runs as ccc_app (the app's role, which cannot bypass RLS) and logs in like the SetDatabaseUser middleware.
-- Everything is inside one transaction and ends with ROLLBACK, so no data is changed.
--
-- Run (from the back-end folder):
--   psql -U postgres -d ccc_portal -q -f database\proofs\policy_tests.sql

BEGIN;
SET LOCAL ROLE ccc_app;

-- "Log in" helper: sets app.user_id and app.role for the rest of the transaction
CREATE PROCEDURE pg_temp.login(p_email text, p_role text) LANGUAGE sql AS $$
    SELECT set_config('app.user_id', COALESCE((SELECT id::text FROM users WHERE email = p_email), ''), true),
           set_config('app.role', p_role, true);
$$;

-- Turns a row count into "ALLOWED (n rows)" or "DENIED (0 rows)"
CREATE FUNCTION pg_temp.verdict(n bigint, what text DEFAULT '') RETURNS text LANGUAGE sql AS $$
    SELECT CASE WHEN n > 0 THEN 'ALLOWED' ELSE 'DENIED' END
           || ' (' || n || CASE WHEN n = 1 THEN ' row' ELSE ' rows' END || what || ')';
$$;

-- Results table
CREATE TEMP TABLE proof (no serial, policy text, test text, expected text, result text);

-- Setup as the registrar: remember the ids we need, and make sure the 2nd-semester period is open today
CALL pg_temp.login('registrar@ccc.test', 'registrar');
CREATE TEMP TABLE ids AS
    SELECT 'juan_student' AS name, s.id FROM students s JOIN users u ON u.id = s.user_id WHERE u.email = 'student@ccc.test'
    UNION ALL SELECT 'maria_student', s.id FROM students s JOIN users u ON u.id = s.user_id WHERE u.email = 'student2@ccc.test'
    UNION ALL SELECT 'ge101_section', cs.id FROM class_sections cs JOIN subjects sb ON sb.id = cs.subject_id WHERE sb.code = 'GE101' AND cs.semester = '1st'
    UNION ALL SELECT 'pa102_section', cs.id FROM class_sections cs JOIN subjects sb ON sb.id = cs.subject_id WHERE sb.code = 'PA102' AND cs.semester = '1st'
    UNION ALL SELECT 'juan_ge101_grade', g.id FROM grades g JOIN enrollments e ON e.id = g.enrollment_id
              JOIN class_sections cs ON cs.id = e.class_section_id JOIN subjects sb ON sb.id = cs.subject_id
              JOIN students s ON s.id = e.student_id JOIN users u ON u.id = s.user_id
              WHERE sb.code = 'GE101' AND u.email = 'student@ccc.test'
    UNION ALL SELECT 'juan_pa102_grade', g.id FROM grades g JOIN enrollments e ON e.id = g.enrollment_id
              JOIN class_sections cs ON cs.id = e.class_section_id JOIN subjects sb ON sb.id = cs.subject_id
              JOIN students s ON s.id = e.student_id JOIN users u ON u.id = s.user_id
              WHERE sb.code = 'PA102' AND u.email = 'student@ccc.test';
UPDATE enrollment_periods
   SET opens_on = LEAST(opens_on, CURRENT_DATE), closes_on = GREATEST(closes_on, CURRENT_DATE)
 WHERE school_year = '2026-2027' AND semester = '2nd';

-- ===================== STUDENTS =====================
CALL pg_temp.login('student@ccc.test', 'student');
INSERT INTO proof (policy, test, expected, result)
SELECT 'students_own_row', 'Juan reads his own student record', 'ALLOWED',
       pg_temp.verdict(count(*))
  FROM students WHERE id = (SELECT id FROM ids WHERE name = 'juan_student');
INSERT INTO proof (policy, test, expected, result)
SELECT 'students_own_row', 'Juan reads Maria''s student record', 'DENIED',
       pg_temp.verdict(count(*))
  FROM students WHERE id = (SELECT id FROM ids WHERE name = 'maria_student');

CALL pg_temp.login('registrar@ccc.test', 'registrar');
INSERT INTO proof (policy, test, expected, result)
SELECT 'students_staff_all', 'Registrar reads all student records', 'ALLOWED',
       pg_temp.verdict(count(*))
  FROM students;
CALL pg_temp.login('', '');
INSERT INTO proof (policy, test, expected, result)
SELECT 'students_staff_all', 'Not logged in: reads all student records', 'DENIED',
       pg_temp.verdict(count(*))
  FROM students;

-- ===================== ENROLLMENTS =====================
CALL pg_temp.login('student@ccc.test', 'student');
INSERT INTO proof (policy, test, expected, result)
SELECT 'enrollments_student_own', 'Juan reads his own enrolled subjects', 'ALLOWED',
       pg_temp.verdict(count(*))
  FROM enrollments WHERE student_id = (SELECT id FROM ids WHERE name = 'juan_student');
INSERT INTO proof (policy, test, expected, result)
SELECT 'enrollments_student_own', 'Juan reads Maria''s enrolled subjects', 'DENIED',
       pg_temp.verdict(count(*))
  FROM enrollments WHERE student_id = (SELECT id FROM ids WHERE name = 'maria_student');

CALL pg_temp.login('faculty@ccc.test', 'faculty');
INSERT INTO proof (policy, test, expected, result)
SELECT 'enrollments_faculty_select', 'Faculty reads the class list of HIS section (GE101)', 'ALLOWED',
       pg_temp.verdict(count(*))
  FROM enrollments WHERE class_section_id = (SELECT id FROM ids WHERE name = 'ge101_section');
INSERT INTO proof (policy, test, expected, result)
SELECT 'enrollments_faculty_select', 'Faculty reads another teacher''s class list (PA102)', 'DENIED',
       pg_temp.verdict(count(*))
  FROM enrollments WHERE class_section_id = (SELECT id FROM ids WHERE name = 'pa102_section');

-- ===================== GRADES =====================
DO $$
DECLARE n int;
BEGIN
    UPDATE grades SET grade = 1.50 WHERE id = (SELECT id FROM ids WHERE name = 'juan_ge101_grade');
    GET DIAGNOSTICS n = ROW_COUNT;
    INSERT INTO proof (policy, test, expected, result) VALUES ('grades_faculty_update',
        'Faculty encodes a grade in HIS section (Juan, GE101)', 'ALLOWED',
        pg_temp.verdict(n, ' updated'));

    UPDATE grades SET grade = 1.00 WHERE id = (SELECT id FROM ids WHERE name = 'juan_pa102_grade');
    GET DIAGNOSTICS n = ROW_COUNT;
    INSERT INTO proof (policy, test, expected, result) VALUES ('grades_faculty_update',
        'Faculty encodes a grade in another teacher''s section (Juan, PA102)', 'DENIED',
        pg_temp.verdict(n, ' updated'));
END $$;

CALL pg_temp.login('student@ccc.test', 'student');
INSERT INTO proof (policy, test, expected, result)
SELECT 'grades_student_own', 'Juan reads his own grades', 'ALLOWED',
       pg_temp.verdict(count(*))
  FROM grades;
DO $$
DECLARE n int;
BEGIN
    UPDATE grades SET grade = 1.00 WHERE id = (SELECT id FROM ids WHERE name = 'juan_pa102_grade');
    GET DIAGNOSTICS n = ROW_COUNT;
    INSERT INTO proof (policy, test, expected, result) VALUES ('grades_student_own',
        'Juan changes his own grade to 1.00', 'DENIED',
        pg_temp.verdict(n, ' updated'));
END $$;

-- ===================== ENROLLMENT REQUESTS (approval flow) =====================
DO $$
BEGIN
    INSERT INTO enrollment_requests (student_id, school_year, semester, status)
    VALUES ((SELECT id FROM ids WHERE name = 'juan_student'), '2026-2027', '2nd', 'pending');
    INSERT INTO proof (policy, test, expected, result) VALUES ('requests_student_insert',
        'Juan sends an enrollment request as pending', 'ALLOWED', 'ALLOWED (1 row inserted)');
EXCEPTION WHEN others THEN
    INSERT INTO proof (policy, test, expected, result) VALUES ('requests_student_insert',
        'Juan sends an enrollment request as pending', 'ALLOWED', 'DENIED (' || SQLERRM || ')');
END $$;
DO $$
BEGIN
    INSERT INTO enrollment_requests (student_id, school_year, semester, status)
    VALUES ((SELECT id FROM ids WHERE name = 'maria_student'), '2026-2027', '2nd', 'pending');
    INSERT INTO proof (policy, test, expected, result) VALUES ('requests_student_insert',
        'Juan sends a request in Maria''s name', 'DENIED', 'ALLOWED (1 row inserted)');
EXCEPTION WHEN others THEN
    INSERT INTO proof (policy, test, expected, result) VALUES ('requests_student_insert',
        'Juan sends a request in Maria''s name', 'DENIED', 'DENIED (' || SQLERRM || ')');
END $$;

CALL pg_temp.login('president@ccc.test', 'president');
DO $$
DECLARE n int;
BEGIN
    UPDATE enrollment_requests SET status = 'approved' WHERE status = 'pending';
    GET DIAGNOSTICS n = ROW_COUNT;
    INSERT INTO proof (policy, test, expected, result) VALUES ('requests_president_update',
        'President approves a PENDING request (skips the dean)', 'DENIED',
        pg_temp.verdict(n, ' updated'));
END $$;

CALL pg_temp.login('dean@ccc.test', 'dean');
DO $$
DECLARE n int;
BEGIN
    UPDATE enrollment_requests SET status = 'dean_recommended' WHERE status = 'pending';
    GET DIAGNOSTICS n = ROW_COUNT;
    INSERT INTO proof (policy, test, expected, result) VALUES ('requests_dean_update',
        'Dean recommends the pending request', 'ALLOWED',
        pg_temp.verdict(n, ' updated'));
END $$;
DO $$
DECLARE n int;
BEGIN
    UPDATE enrollment_requests SET status = 'approved' WHERE status = 'dean_recommended';
    GET DIAGNOSTICS n = ROW_COUNT;
    INSERT INTO proof (policy, test, expected, result) VALUES ('requests_dean_update',
        'Dean approves it himself (president''s step)', 'DENIED',
        pg_temp.verdict(n, ' updated'));
EXCEPTION WHEN others THEN
    INSERT INTO proof (policy, test, expected, result) VALUES ('requests_dean_update',
        'Dean approves it himself (president''s step)', 'DENIED', 'DENIED (' || SQLERRM || ')');
END $$;

-- ===================== ANNOUNCEMENTS =====================
CALL pg_temp.login('student@ccc.test', 'student');
INSERT INTO proof (policy, test, expected, result)
SELECT 'announcements_audience_select', 'Student reads announcements for students', 'ALLOWED',
       pg_temp.verdict(count(*))
  FROM announcements WHERE audience = 'student';
INSERT INTO proof (policy, test, expected, result)
SELECT 'announcements_audience_select', 'Student reads announcements for faculty', 'DENIED',
       pg_temp.verdict(count(*))
  FROM announcements WHERE audience = 'faculty';

-- ===================== RESULT =====================
SELECT no AS "#", policy, test, expected, result,
       CASE WHEN result LIKE expected || '%' THEN 'PASS' ELSE 'FAIL' END AS "check"
  FROM proof ORDER BY no;

ROLLBACK;