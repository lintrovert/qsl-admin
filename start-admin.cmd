@echo off
setlocal
cd /d "%~dp0"
if not defined QSL_ADMIN_PHP if exist "var\php-path.txt" set /p "QSL_ADMIN_PHP="<"var\php-path.txt"
if not defined QSL_ADMIN_PHP set "QSL_ADMIN_PHP=php"
"%QSL_ADMIN_PHP%" -v >nul 2>&1
if errorlevel 1 (
  echo PHP was not found. Add PHP to PATH or set QSL_ADMIN_PHP.
  pause
  exit /b 1
)
echo QSL Manager - http://127.0.0.1:8093/
"%QSL_ADMIN_PHP%" -S 127.0.0.1:8093 -t public
if errorlevel 1 pause
