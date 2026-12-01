@echo off
setlocal
cd /d "%~dp0"
set "CBS_PHP=C:\xampp\php\php.exe"
if not exist "%CBS_PHP%" set "CBS_PHP=php.exe"
echo Open http://127.0.0.1:8086/ after PHP starts.
"%CBS_PHP%" -S 127.0.0.1:8086 -t public public/router.php
pause
