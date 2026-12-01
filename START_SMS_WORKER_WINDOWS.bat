@echo off
setlocal
cd /d "%~dp0"
rem SMS needs PHP with the curl extension. XAMPP's PHP has it; some other PHP installs do not.
set "CBS_PHP=C:\xampp\php\php.exe"
if not exist "%CBS_PHP%" set "CBS_PHP=php.exe"
echo SMS worker running. Sends queued SMS every 30 seconds. Close this window to stop.
echo (Set SMS_SEND_ENABLED=0 in .env to queue without sending.)
:loop
"%CBS_PHP%" bin\sms_worker.php --limit=25
timeout /t 30 /nobreak >nul
goto loop
