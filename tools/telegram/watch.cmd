@echo off
REM Pantau DM tanpa GitHub Actions. Butuh TG_API_ID, TG_API_HASH, TG_SESSION
REM di environment. Jalankan login.cmd sekali kalau belum punya session lokal.
cd /d "%~dp0"
if "%TG_SESSION%"=="" (
  echo TG_SESSION belum diset di jendela ini.
  echo Jalankan dulu:  set TG_API_ID=... ^&^& set TG_API_HASH=... ^&^& set TG_SESSION=...
  echo Session bisa didapat dari login.cmd sekali jalan.
  exit /b 1
)
".venv\Scripts\python.exe" watch.py %1
