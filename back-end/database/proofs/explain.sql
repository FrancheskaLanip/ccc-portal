-- PROOF: the indexes are used by the app's main queries.
-- With only a few rows, PostgreSQL may choose a Seq Scan because reading the whole tiny table is cheaper.
-- enable_seqscan = off makes it show the index plan, which proves the index exists and works.
SET enable_seqscan = off;

-- 1) Approval queue (dean): uses enrollments_status_index
EXPLAIN ANALYZE
SELECT * FROM enrollments WHERE status = 'pending' ORDER BY submitted_at;

-- 2) A student's enrollments (My Subjects): uses enrollments_student_id_index
EXPLAIN ANALYZE
SELECT * FROM enrollments
WHERE student_id = (SELECT id FROM students WHERE student_number = 'CCC-2026-0001');

-- 3) Login / search by student number: uses students_student_number_unique
EXPLAIN ANALYZE
SELECT * FROM students WHERE student_number = 'CCC-2026-0001';

RESET enable_seqscan;