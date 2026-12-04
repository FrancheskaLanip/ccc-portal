-- PROOF: row counts (run on the original and on the restored copy; they must match)
SELECT 'users' AS table_name, count(*) FROM users
UNION ALL SELECT 'programs', count(*) FROM programs
UNION ALL SELECT 'students', count(*) FROM students
UNION ALL SELECT 'subjects', count(*) FROM subjects
UNION ALL SELECT 'program_subject', count(*) FROM program_subject
UNION ALL SELECT 'class_sections', count(*) FROM class_sections
UNION ALL SELECT 'enrollment_periods', count(*) FROM enrollment_periods
UNION ALL SELECT 'enrollment_requests', count(*) FROM enrollment_requests
UNION ALL SELECT 'enrollments', count(*) FROM enrollments
UNION ALL SELECT 'grades', count(*) FROM grades
UNION ALL SELECT 'announcements', count(*) FROM announcements
UNION ALL SELECT 'policies', count(*) FROM pg_policies WHERE schemaname = 'public'
UNION ALL SELECT 'triggers', count(*) FROM pg_trigger t
    JOIN pg_class c ON c.oid = t.tgrelid
    JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE NOT t.tgisinternal AND n.nspname = 'public';