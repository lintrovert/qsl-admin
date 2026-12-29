@echo off
setlocal
title 73Desk - Demo
cd /d "%~dp0"
if not defined QSL_ADMIN_PHP if exist "var\php-path.txt" set /p "QSL_ADMIN_PHP="<"var\php-path.txt"
node tests\scan-demo.cjs
if errorlevel 1 pause
