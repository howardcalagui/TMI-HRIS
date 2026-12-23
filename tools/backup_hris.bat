@echo off
REM ============================================================================================================
REM  HRIS nightly backup - database + uploaded files (storage), keeps KEEP_DAYS days, optional second copy.
REM  The encryption keys (.data_key, .face_key) are deliberately NOT included: keep them in two offline places,
REM  apart from the backups, so a stolen backup cannot be decrypted (Deployment Guide, section 8).
REM
REM  One-time setup (as administrator):
REM   1. Backup database account (read-only), in the MariaDB console:
REM        CREATE USER 'hris_backup'@'localhost' IDENTIFIED BY '<long random password>';
REM        GRANT SELECT, LOCK TABLES, SHOW VIEW, TRIGGER, EVENT ON hris.* TO 'hris_backup'@'localhost';
REM   2. Create C:\xampp\mysql\hris_backup.cnf containing three lines:
REM        [client]
REM        user=hris_backup
REM        password=<that password>
REM      and allow only Administrators and SYSTEM to read it (the password is never on the command line).
REM   3. Put BACKUP_ROOT on a second drive; protect it with BitLocker and restrict its folder to administrators -
REM      backups contain personal data.
REM   4. Task Scheduler: run this file daily at 11:00 PM, "Run whether user is logged on or not", highest privileges.
REM  Each run writes OK / FAILED to %BACKUP_ROOT%\backup.log and exits 1 on failure (Task Scheduler shows it).
REM ============================================================================================================
setlocal
set "XAMPP=C:\xampp"
set "HRIS=%XAMPP%\htdocs\hris-php"
set "BACKUP_ROOT=D:\HRIS-Backups"
set "COPY_TO="
set "KEEP_DAYS=30"
set "DB_NAME=hris"
set "DB_DEFAULTS=%XAMPP%\mysql\hris_backup.cnf"

for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd_HHmm"') do set "STAMP=%%i"
set "DEST=%BACKUP_ROOT%\%STAMP%"
if not exist "%BACKUP_ROOT%" mkdir "%BACKUP_ROOT%"
mkdir "%DEST%" || goto fail

REM -- 1. Database (consistent snapshot without locking the HRIS)
"%XAMPP%\mysql\bin\mysqldump.exe" --defaults-extra-file="%DB_DEFAULTS%" --single-transaction --routines --triggers --default-character-set=utf8mb4 %DB_NAME% > "%DEST%\hris.sql"
if errorlevel 1 goto fail
for %%F in ("%DEST%\hris.sql") do if %%~zF LSS 1000 goto fail

REM -- 2. Uploaded files, without the two encryption keys
robocopy "%HRIS%\storage" "%DEST%\storage" /E /XF .data_key .face_key /R:2 /W:5 /NFL /NDL /NJH /NJS /NP
if errorlevel 8 goto fail

REM -- 3. Optional second copy (network share or external drive), e.g. set "COPY_TO=\\nas\hris-backups"
if not "%COPY_TO%"=="" (
  robocopy "%DEST%" "%COPY_TO%\%STAMP%" /E /R:2 /W:5 /NFL /NDL /NJH /NJS /NP
  if errorlevel 8 goto fail
)

REM -- 4. Remove backup sets older than KEEP_DAYS days
forfiles /p "%BACKUP_ROOT%" /d -%KEEP_DAYS% /c "cmd /c if @isdir==TRUE rmdir /s /q @path" >nul 2>&1

echo %date% %time% OK %DEST%>> "%BACKUP_ROOT%\backup.log"
exit /b 0

:fail
echo %date% %time% FAILED %DEST%>> "%BACKUP_ROOT%\backup.log"
exit /b 1
