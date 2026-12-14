@echo off
setlocal EnableExtensions EnableDelayedExpansion

rem 优先使用 64 位 .NET Framework 编译器；不存在时回退到 32 位编译器。
set "CSC=%WINDIR%\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
if not exist "%CSC%" set "CSC=%WINDIR%\Microsoft.NET\Framework\v4.0.30319\csc.exe"
if not exist "%CSC%" (
    echo .NET Framework C# compiler was not found.
    exit /b 1
)

if not exist "%~dp0bin" mkdir "%~dp0bin"

rem 如果指定了输出文件名则使用该名称，否则生成默认的任务执行器。
set "OUTPUT=%~dp0bin\StudyNoteTaskRunner.exe"
if not "%~1"=="" set "OUTPUT=%~dp0bin\%~1"

rem 将任务包中的所有文件嵌入程序，并保留原有相对目录结构。
rem 任务包根目录必须包含 task.bat 或 task.cmd 作为入口脚本。
set "TASK_DIR=%~dp0TaskPackage"
set "RESOURCE_ARGS="
if exist "%TASK_DIR%\task.bat" (
  for /R "%TASK_DIR%" %%F in (*) do (
    set "REL=%%~fF"
    set "REL=!REL:%TASK_DIR%=!"
    if "!REL:~0,1!"=="\" set "REL=!REL:~1!"
    set "REL=!REL:\=/!"
    set "RESOURCE_ARGS=!RESOURCE_ARGS! /resource:"%%~fF",StudyNoteTaskPackage/!REL!"
  )
) else if exist "%TASK_DIR%\task.cmd" (
  for /R "%TASK_DIR%" %%F in (*) do (
    set "REL=%%~fF"
    set "REL=!REL:%TASK_DIR%=!"
    if "!REL:~0,1!"=="\" set "REL=!REL:~1!"
    set "REL=!REL:\=/!"
    set "RESOURCE_ARGS=!RESOURCE_ARGS! /resource:"%%~fF",StudyNoteTaskPackage/!REL!"
  )
) else (
  echo Embedded task package is missing: TaskPackage\task.bat or TaskPackage\task.cmd
  exit /b 1
)

rem 编译为 Windows 图形界面程序，并嵌入管理员权限清单和任务资源。
"%CSC%" /nologo /target:winexe /platform:anycpu ^
  /out:"%OUTPUT%" ^
  /win32manifest:"%~dp0app.manifest" ^
  /reference:System.dll /reference:System.Core.dll /reference:System.Windows.Forms.dll /reference:System.Web.Extensions.dll /reference:Microsoft.CSharp.dll ^
  /resource:"%~dp0report-url.txt",ThreatIntelFirewallTool.report-url.txt ^
  %RESOURCE_ARGS% ^
  "%~dp0Program.cs"
if errorlevel 1 exit /b 1

rem 输出生成的可执行文件路径。
echo Built: %OUTPUT%
exit /b 0
