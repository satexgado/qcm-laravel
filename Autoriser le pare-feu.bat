@echo off
chcp 65001 >nul
rem A faire UNE SEULE FOIS : autorise le QCM dans le pare-feu Windows (demande la confirmation administrateur).
cd /d "%~dp0"
call "deploy\windows\autoriser-pare-feu.bat"