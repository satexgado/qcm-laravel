@echo off
rem Autorise le QCM dans le pare-feu Windows (une seule fois). Demande la confirmation administrateur.
net session >nul 2>&1
if %errorlevel% neq 0 (
    echo Demande des droits administrateur...
    powershell -NoProfile -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0autoriser-pare-feu.ps1"
echo.
pause
