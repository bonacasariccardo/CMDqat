@echo off
if "%~1"=="" goto install
if /I "%~1"=="-uninstall" if "%~2"=="" goto uninstall
>&2 echo Uso: CMDqat_setup.cmd [-uninstall]
exit /b 2
:install
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0CMDqat_install_B7F16236.ps1" -PhpScript "%~dp0CMDqat_2341BB7E.php"
exit /b %errorlevel%
:uninstall
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0CMDqat_uninstall_E8912D7E.ps1"
exit /b %errorlevel%