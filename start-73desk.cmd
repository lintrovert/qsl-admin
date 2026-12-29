@echo off
setlocal
cd /d "%~dp0"
title 73Desk
if not defined DESK_EXE set "DESK_EXE=%~dp073desk.exe"
if not exist "%DESK_EXE%" (
 echo 73Desk executable missing. Build or extract the Windows package first.
 pause
 exit /b 1
)
"%DESK_EXE%" %*
if errorlevel 1 pause
