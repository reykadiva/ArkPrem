@echo off
REM Jalankan login.py pakai venv 3.11 yang sudah disiapkan.
REM Hasilnya satu baris session string. Jangan tempel di chat, langsung ke GitHub secret.
cd /d "%~dp0"
if not exist ".venv\Scripts\python.exe" (
  echo venv belum ada. jalankan dulu:
  echo   py -3.11 -m venv .venv
  echo   .venv\Scripts\python.exe -m pip install -r requirements.txt
  exit /b 1
)
".venv\Scripts\python.exe" login.py
