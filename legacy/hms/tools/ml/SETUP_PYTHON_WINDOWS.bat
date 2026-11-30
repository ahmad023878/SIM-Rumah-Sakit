@echo off
setlocal
cd /d "%~dp0"
python -m pip install --upgrade pip
python -m pip install -r requirements.txt
if errorlevel 1 (
  echo Installation gagal. Coba jalankan: py -3 -m pip install -r requirements.txt
  pause
  exit /b 1
)
echo Dependensi M3 berhasil dipasang.
pause
