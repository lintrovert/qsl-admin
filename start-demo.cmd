@echo off
setlocal
cd /d "%~dp0"
if not defined DESK_EXE set "DESK_EXE=%~dp073desk.exe"
"%DESK_EXE%" -demo -addr 127.0.0.1:8096
if errorlevel 1 pause
