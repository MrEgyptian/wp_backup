@echo off
setlocal EnableExtensions EnableDelayedExpansion

set "ROOT_DIR=%~dp0"
if "%ROOT_DIR:~-1%"=="\" set "ROOT_DIR=%ROOT_DIR:~0,-1%"

set "PLUGIN_SLUG=wp-backup"
set "MAIN_FILE=%ROOT_DIR%\%PLUGIN_SLUG%.php"
set "DIST_DIR=%ROOT_DIR%\dist"

if not exist "%MAIN_FILE%" (
    echo Error: Main plugin file not found at "%MAIN_FILE%" 1>&2
    exit /b 1
)

set "BUILD_MAIN_FILE=%MAIN_FILE%"
for /f "usebackq delims=" %%V in (`powershell -NoProfile -Command "if ((Get-Content -LiteralPath $env:BUILD_MAIN_FILE -Raw) -match '(?m)^\s*\*\s*Version:\s*([^\s]+)') { $matches[1] }"`) do (
    set "VERSION=%%V"
)

if not defined VERSION (
    echo Error: Could not extract plugin version from "%MAIN_FILE%" 1>&2
    exit /b 1
)

where php >nul 2>&1
if %ERRORLEVEL%==0 (
    echo Running PHP syntax checks...
    for /r "%ROOT_DIR%" %%F in (*.php) do (
        echo "%%F" | findstr /i /c:"\dist\" /c:"\vendor\" >nul
        if errorlevel 1 (
            php -l "%%F" >nul || exit /b 1
        )
    )
) else (
    echo Warning: php CLI not found; skipping syntax check. 1>&2
)

set "STAGE_ROOT=%TEMP%\%PLUGIN_SLUG%-build-%RANDOM%%RANDOM%"
set "STAGE_DIR=%STAGE_ROOT%\%PLUGIN_SLUG%"

mkdir "%STAGE_DIR%" || exit /b 1
if not exist "%DIST_DIR%" mkdir "%DIST_DIR%" || (
    rmdir /s /q "%STAGE_ROOT%" 2>nul
    exit /b 1
)

for %%F in ("%PLUGIN_SLUG%.php" "README.md" "LICENSE" "readme.txt") do (
    if exist "%ROOT_DIR%\%%~F" (
        copy /y "%ROOT_DIR%\%%~F" "%STAGE_DIR%\" >nul || (
            rmdir /s /q "%STAGE_ROOT%" 2>nul
            exit /b 1
        )
    )
)

for %%D in ("includes" "src" "assets" "languages") do (
    if exist "%ROOT_DIR%\%%~D\" (
        xcopy /e /i /q /y "%ROOT_DIR%\%%~D" "%STAGE_DIR%\%%~D\" >nul || (
            rmdir /s /q "%STAGE_ROOT%" 2>nul
            exit /b 1
        )
    )
)

set "BUILD_STAGE_DIR=%STAGE_DIR%"
powershell -NoProfile -Command "Get-ChildItem -LiteralPath $env:BUILD_STAGE_DIR -Recurse -Force | Where-Object { $_.Name -like '.*' -or $_.Name -eq 'Thumbs.db' } | Remove-Item -Recurse -Force"

set "ARCHIVE_NAME=%PLUGIN_SLUG%-%VERSION%.zip"
set "ARCHIVE_PATH=%DIST_DIR%\%ARCHIVE_NAME%"

if exist "%ARCHIVE_PATH%" del /f /q "%ARCHIVE_PATH%"

echo Building "%ARCHIVE_PATH%"...
set "BUILD_ARCHIVE_PATH=%ARCHIVE_PATH%"
set "BUILD_PLUGIN_SLUG=%PLUGIN_SLUG%"
powershell -NoProfile -Command "Add-Type -AssemblyName System.IO.Compression.FileSystem; $zip = [System.IO.Compression.ZipFile]::Open($env:BUILD_ARCHIVE_PATH, 'Create'); try { Get-ChildItem -LiteralPath $env:BUILD_STAGE_DIR -Recurse -File | ForEach-Object { $rel = $env:BUILD_PLUGIN_SLUG + '/' + $_.FullName.Substring($env:BUILD_STAGE_DIR.Length + 1).Replace('\', '/'); [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $_.FullName, $rel, [System.IO.Compression.CompressionLevel]::Optimal) | Out-Null } } finally { $zip.Dispose() }"
set "ZIP_ERR=%ERRORLEVEL%"

rmdir /s /q "%STAGE_ROOT%" 2>nul

if not "%ZIP_ERR%"=="0" (
    echo Error: Failed to create archive "%ARCHIVE_PATH%" 1>&2
    exit /b %ZIP_ERR%
)

echo Done: "%ARCHIVE_PATH%"
for %%A in ("%ARCHIVE_PATH%") do echo Size: %%~zA bytes

endlocal
exit /b 0
