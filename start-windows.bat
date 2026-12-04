@echo off
chcp 65001 >nul
cd /d "%~dp0"
set "PORT=8080"
if not "%~1"=="" set "PORT=%~1"

set "PHP_EXE=%~dp0php\php.exe"
if not exist "%PHP_EXE%" (
  where php >nul 2>nul
  if errorlevel 1 (
    echo [错误] 没找到 PHP。请把 php 运行时放在本目录的 php\ 子目录里，
    echo        或安装 PHP 8.1+ 并加入系统 PATH。
    pause
    exit /b 1
  )
  set "PHP_EXE=php"
)

echo.
echo   ============================================
echo     影视仓管理台
echo   ============================================
echo     本机访问:   http://127.0.0.1:%PORT%/manager.php
for /f "tokens=2 delims=:" %%a in ('ipconfig ^| findstr /c:"IPv4"') do (
  for /f "tokens=* delims= " %%b in ("%%a") do echo     局域网访问: http://%%b:%PORT%/manager.php
)
echo     激活页:     http://127.0.0.1:%PORT%/activate.php
echo.
echo     首次打开会让你创建管理员账号，直接填就行。
echo     手机/电视/模拟器要用「局域网访问」那一行的地址。
echo     关闭这个窗口 = 停止服务。
echo   ============================================
echo.

start "" http://127.0.0.1:%PORT%/manager.php
"%PHP_EXE%" -S 0.0.0.0:%PORT%
pause
