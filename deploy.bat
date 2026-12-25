@echo off
setlocal EnableExtensions
chcp 65001 >nul
cd /d "%~dp0"

echo ==================================================
echo  AUTO DEPLOY: Local -> GitHub -> cPanel -> Domain
echo ==================================================
echo.

REM 1. Update snapshot skema database lokal (tanpa data)
if exist "C:\xampp8\php\php.exe" (
    echo [1/4] Mengecek perubahan skema database lokal...
    "C:\xampp8\php\php.exe" "scripts\export_schema.php"
    if errorlevel 1 (
        echo [WARN] Snapshot database dilewati (pastikan MySQL XAMPP aktif jika ada perubahan tabel/kolom).
    )
) else (
    echo [1/4] PHP XAMPP tidak ditemukan, melewati export skema.
)
echo.

REM 2. Cek status perubahan Git
echo [2/4] Memeriksa perubahan file...
git status --short
echo.

for /f %%i in ('git status --porcelain') do set HAS_CHANGES=1
if not defined HAS_CHANGES (
    echo Tidak ada perubahan baru untuk di-commit.
    choice /C YN /M "Tetap jalankan git push origin main"
    if errorlevel 2 goto :end
    goto :push
)

REM 3. Commit perubahan
set "MSG=%~1"
if "%MSG%"=="" (
    set /p MSG="Masukkan pesan commit (Enter = otomatis): "
)
if "%MSG%"=="" (
    for /f "tokens=1-3 delims=/- " %%a in ("%date%") do set D=%%a-%%b-%%c
    set "MSG=Auto deploy %date% %time:~0,5%"
)

echo.
echo [3/4] Menyimpan commit...
git add -A
git commit -m "%MSG%"
if errorlevel 1 (
    echo [ERR] Commit gagal.
    goto :pause_end
)

:push
echo.
echo [4/4] Mengirim ke GitHub (otomatis memicu cPanel Repo -> Domain)...
git push origin main
if errorlevel 1 (
    echo [ERR] Push ke GitHub gagal. Periksa koneksi / autentikasi GitHub.
    goto :pause_end
)

echo.
echo ==================================================
echo  BERHASIL PUSH KE GITHUB!
echo  Pantau proses deploy ke cPanel di:
echo  https://github.com/afas45/sarungsantristore/actions
echo ==================================================

:pause_end
echo.
if "%~1"=="" pause
:end
endlocal
