@echo off
REM ==========================================================================================================
REM  HRIS attendance kiosk - opens the kiosk page full screen on this PC's monitor (Microsoft Edge kiosk mode).
REM
REM  One-time setup on this PC:
REM   1. Sign in to the HRIS in Edge (normal window) as HR, open Time & Attendance -> Kiosk devices,
REM      register THIS PC, and click "Allow" when Edge asks to use the camera. Close Edge.
REM   2. Double-click this file. The kiosk opens full screen (exit with Alt+F4).
REM   3. Start automatically after every restart: press Win+R, type  shell:startup , press Enter, and put a
REM      shortcut to this file in the folder that opens.
REM
REM  KIOSK_URL: http://localhost/... works with the camera when XAMPP runs on THIS PC. If the HRIS runs on
REM  another computer, use its https:// address (browsers allow the camera only on HTTPS or localhost).
REM ==========================================================================================================
setlocal
set "KIOSK_URL=http://localhost/hris-php/kiosk.php"

REM Keep the screen on (no sleep / screen off while plugged in)
powercfg /change monitor-timeout-ac 0 >nul 2>&1
powercfg /change standby-timeout-ac 0 >nul 2>&1

set "EDGE=%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe"
if not exist "%EDGE%" set "EDGE=%ProgramFiles%\Microsoft\Edge\Application\msedge.exe"
if not exist "%EDGE%" (
  echo Microsoft Edge was not found. Open %KIOSK_URL% in Chrome and press F11 for full screen.
  pause
  exit /b 1
)
start "" "%EDGE%" --kiosk "%KIOSK_URL%" --edge-kiosk-type=fullscreen --no-first-run --disable-features=Translate
exit /b 0
