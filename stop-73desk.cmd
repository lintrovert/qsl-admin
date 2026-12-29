@echo off
setlocal
cd /d "%~dp0"
if not defined DESK_EXE set "DESK_EXE=%~dp073desk.exe"
"%DESK_EXE%" -stop %*
if errorlevel 1 pause
