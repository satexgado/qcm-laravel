@echo off
chcp 65001 >nul
title QCM - Arret
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -File "deploy\windows\arreter-qcm.ps1"
echo.
pause