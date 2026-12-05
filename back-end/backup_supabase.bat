@echo off
REM SUPABASE BACKUP (production): dumps the public schema from Supabase to backups\,
REM then proves it by restoring into a local test database (ccc_restore_supabase)
REM and comparing row counts with the live Supabase database.
REM Connection details are read from .env.production (never commit that file).

setlocal
cd /d "%~dp0"

if not exist ".env.production" (
    echo .env.production not found. Copy .env.production.example and fill it in.
    exit /b 1
)

REM 1. Read the Supabase settings from .env.production
for /f "usebackq eol=# tokens=1,* delims==" %%a in (".env.production") do (
    if "%%a"=="DB_HOST" set "SB_HOST=%%b"
    if "%%a"=="DB_PORT" set "SB_PORT=%%b"
    if "%%a"=="DB_DATABASE" set "SB_DB=%%b"
    if "%%a"=="DB_ADMIN_USERNAME" set "SB_USER=%%b"
    if "%%a"=="DB_ADMIN_PASSWORD" set "SB_PASS=%%b"
)
if not defined SB_PASS (
    echo DB_ADMIN_PASSWORD is empty in .env.production.
    exit /b 1
)
set "SB_PASS=%SB_PASS:"=%"

for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd_HHmm"') do set STAMP=%%i
if not exist backups mkdir backups
set "FILE=backups\supabase_%STAMP%.dump"
set "COUNTS=database\proofs\counts.sql"
set TEST_DB=ccc_restore_supabase

REM 2. Back up Supabase (only the public schema = our tables)
echo [1/4] Backing up Supabase (%SB_HOST%)...
set "PGPASSWORD=%SB_PASS%"
set PGSSLMODE=require
pg_dump -h %SB_HOST% -p %SB_PORT% -U %SB_USER% -d %SB_DB% -n public -Fc -f "%FILE%"
if errorlevel 1 goto :fail
for %%A in ("%FILE%") do if %%~zA==0 goto :fail
set BACKUP_OK=1
echo Backup done: %FILE%

REM 3. Count rows on the live Supabase database
echo [2/4] Counting rows on Supabase...
psql -h %SB_HOST% -p %SB_PORT% -U %SB_USER% -d %SB_DB% -At -f "%COUNTS%" > "%TEMP%\ccc_supabase.txt" || goto :fail

REM 4. Switch to LOCAL postgres and restore the backup into a test database
set PGSSLMODE=
set "PGPASSWORD="
set PGHOST=localhost
set PGUSER=postgres
echo.
echo Now connecting to your LOCAL PostgreSQL.
for /f "delims=" %%p in ('powershell -NoProfile -Command "$s = Read-Host 'Password for local postgres' -AsSecureString; [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))"') do set "PGPASSWORD=%%p"

echo [3/4] Restoring the backup into local %TEST_DB%...
dropdb --if-exists %TEST_DB% || goto :fail
createdb %TEST_DB% || goto :fail
REM Supabase adds a "pg_attver" column option that plain PostgreSQL does not know.
REM So: turn the dump into SQL, remove those lines, then load the cleaned SQL.
set "RAW_SQL=%TEMP%\ccc_supabase_raw.sql"
set "CLEAN_SQL=%TEMP%\ccc_supabase_clean.sql"
pg_restore --no-owner --no-privileges -f "%RAW_SQL%" "%FILE%" || goto :fail
powershell -NoProfile -Command "$l = Get-Content -Encoding UTF8 '%RAW_SQL%' | Where-Object { $_ -notmatch 'SET \(pg_attver=' }; [IO.File]::WriteAllLines('%CLEAN_SQL%', [string[]]$l)" || goto :fail
psql -q -o NUL -d %TEST_DB% -f "%CLEAN_SQL%"
echo NOTE: an error "schema public already exists" above is harmless.
del "%RAW_SQL%" "%CLEAN_SQL%" 2>nul

REM 5. Compare
echo [4/4] Comparing row counts...
psql -d %TEST_DB% -At -f "%COUNTS%" > "%TEMP%\ccc_restored_sb.txt" || goto :fail

echo.
echo SUPABASE (production)
type "%TEMP%\ccc_supabase.txt"
echo.
echo RESTORED (%TEST_DB%, local)
type "%TEMP%\ccc_restored_sb.txt"
echo.

fc "%TEMP%\ccc_supabase.txt" "%TEMP%\ccc_restored_sb.txt" >nul
if errorlevel 1 (
    echo RESULT: counts are DIFFERENT. Check the errors above.
) else (
    echo RESULT: counts MATCH. The Supabase backup restores correctly.
)
exit /b 0

:fail
echo FAILED. See the error above.
if not defined BACKUP_OK if exist "%FILE%" del "%FILE%"
exit /b 1