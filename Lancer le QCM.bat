@echo off
chcp 65001 >nul
title QCM - Serveur de salle
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -File "deploy\windows\lancer-qcm.ps1" %*
if errorlevel 1 (
    echo.
    echo Le QCM n'a pas pu demarrer. Lisez le message d'erreur ci-dessus.
    pause
)