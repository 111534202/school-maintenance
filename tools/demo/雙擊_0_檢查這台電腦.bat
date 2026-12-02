@echo off
chcp 65001 >nul
where python >nul 2>nul
if errorlevel 1 (
  echo [缺] 這台電腦沒有 Python。請安裝 Python 3，安裝時勾選 Add python.exe to PATH。
  pause
  exit /b 1
)
python "%~dp0check.py"
pause
