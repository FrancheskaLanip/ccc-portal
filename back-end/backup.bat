@echo off
REM BACKUP: saves the ccc_portal database to backups\ as a timestamped .dump file.
REM Runs as postgres, because ccc_app is limited by RLS and would make an incomplete dump.
REM The password is asked when you run it; it is NOT saved in this file.

setlocal
cd /d "%~dp0"

set DB=ccc_portal
set PGUSER=postgres
set PGHOST=localhost

if not exist backups mkdir backups

REM Date and time for the file name, e.g. ccc_portal_2026-12-04_0640.dump
for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd_HHmm"') do set STAMP=%%i
set "FILE=backups\ccc_portal_%STAMP%.dump"

if not defined PGPASSWORD for /f "delims=" %%p in ('powershell -NoProfile -Command "$s = Read-Host 'Password for postgres' -AsSecureString; [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))"') do set "PGPASSWORD=%%p"

echo Backing up %DB% to %FILE%...
pg_dump -Fc -f "%FILE%" %DB%
if errorlevel 1 goto :fail

REM Make sure the file is not empty
for %%A in ("%FILE%") do if %%~zA==0 goto :fail

echo Backup done: %FILE%
exit /b 0

:fail
echo Backup FAILED. See the error above.
if exist "%FILE%" del "%FILE%"
exit /b 1