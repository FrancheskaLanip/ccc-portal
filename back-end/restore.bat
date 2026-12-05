@echo off
REM RESTORE PROOF: restores a backup into a separate test database
REM (ccc_restore_test) and compares row counts with the real database.
REM It never changes the real ccc_portal database.
REM
REM Usage (from the back-end folder):
REM   restore.bat                      uses the newest non-empty backup in backups\
REM   restore.bat backups\file.dump    uses a specific backup

setlocal
cd /d "%~dp0"

set DB=ccc_portal
set TEST_DB=ccc_restore_test
set PGUSER=postgres
set PGHOST=localhost
set "COUNTS=database\proofs\counts.sql"
set "DUMP="

REM 1. Pick the backup file (skips empty 0-byte files)
if not "%~1"=="" (
    set "DUMP=%~f1"
) else (
    for /f "delims=" %%F in ('dir /b /s /o-d /a-d "backups\*.dump" 2^>nul') do (
        if not defined DUMP if %%~zF GTR 0 set "DUMP=%%F"
    )
)

if not defined DUMP (
    echo No backup found. Run backup.bat first.
    exit /b 1
)
if not exist "%DUMP%" (
    echo File not found: %DUMP%
    exit /b 1
)
for %%A in ("%DUMP%") do if %%~zA==0 (
    echo %DUMP% is empty ^(0 bytes^). That backup failed.
    exit /b 1
)
echo Using backup: %DUMP%

REM 2. Ask for the postgres password once (it is not saved in this file)
if not defined PGPASSWORD for /f "delims=" %%p in ('powershell -NoProfile -Command "$s = Read-Host 'Password for postgres' -AsSecureString; [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))"') do set "PGPASSWORD=%%p"

REM 3. Make a fresh, empty test database
echo.
echo [1/3] Creating a fresh %TEST_DB% database...
dropdb --if-exists %TEST_DB% || goto :fail
createdb %TEST_DB% || goto :fail

REM 4. Restore the backup into it
echo [2/3] Restoring the backup into %TEST_DB%...
pg_restore -d %TEST_DB% "%DUMP%"
if errorlevel 1 echo WARNING: pg_restore reported some errors above. Check if they matter.

REM 5. Count rows in both databases and compare
echo [3/3] Comparing row counts...
psql -d %DB% -At -f "%COUNTS%" > "%TEMP%\ccc_original.txt" || goto :fail
psql -d %TEST_DB% -At -f "%COUNTS%" > "%TEMP%\ccc_restored.txt" || goto :fail

echo.
echo ORIGINAL (%DB%)
type "%TEMP%\ccc_original.txt"
echo.
echo RESTORED (%TEST_DB%)
type "%TEMP%\ccc_restored.txt"
echo.

fc "%TEMP%\ccc_original.txt" "%TEMP%\ccc_restored.txt" >nul
if errorlevel 1 (
    echo RESULT: counts are DIFFERENT. If data changed after the backup, run backup.bat again first.
) else (
    echo RESULT: counts MATCH. The backup restores correctly.
)
exit /b 0

:fail
echo Restore stopped because a command failed. See the error above.
exit /b 1