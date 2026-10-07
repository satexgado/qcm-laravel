@echo off
chcp 65001 >nul
title QCM - Diagnostic reseau
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -File "deploy\windows\diagnostic.ps1"
echo.
pause