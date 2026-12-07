@echo off
rem wa-gateway/start-gateway.cmd - Jalankan HRIS WA Gateway (port 3312, nomor bot HRIS); hidup ulang otomatis bila berhenti.
cd /d "%~dp0"
:loop
node server.js >> gateway.log 2>&1
timeout /t 5 /nobreak >nul
goto loop
