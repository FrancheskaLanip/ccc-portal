-- PROOF: the SAME query gives different rows for different users (RLS).
-- It acts as ccc_app (the app's role) and sets app.user_id / app.role like the SetDatabaseUser middleware.
-- ROLLBACK at the end, so nothing is changed.
BEGIN;
SET LOCAL ROLE ccc_app;

SELECT set_config('app.user_id', (SELECT id::text FROM users WHERE email = 'student@ccc.test'), true),
       set_config('app.role', 'student', true);
SELECT 'Juan sees' AS who, count(*) AS enrollments FROM enrollments;

SELECT set_config('app.user_id', (SELECT id::text FROM users WHERE email = 'student2@ccc.test'), true);
SELECT 'Maria sees' AS who, count(*) AS enrollments FROM enrollments;

SELECT set_config('app.user_id', (SELECT id::text FROM users WHERE email = 'registrar@ccc.test'), true),
       set_config('app.role', 'registrar', true);
SELECT 'Registrar sees' AS who, count(*) AS enrollments FROM enrollments;

ROLLBACK;