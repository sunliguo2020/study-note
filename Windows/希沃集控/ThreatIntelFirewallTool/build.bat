@echo off
setlocal EnableExtensions EnableDelayedExpansion

set "CSC=%WINDIR%\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
if not exist "%CSC%" set "CSC=%WINDIR%\Microsoft.NET\Framework\v4.0.30319\csc.exe"
if not exist "%CSC%" (
    echo .NET Framework C# compiler was not found.
    exit /b 1
)

if not exist "%~dp0bin" mkdir "%~dp0bin"

set "OUTPUT=%~dp0bin\StudyNoteTaskRunner.exe"
if not "%~1"=="" set "OUTPUT=%~dp0bin\%~1"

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

"%CSC%" /nologo /target:winexe /platform:anycpu ^
  /out:"%OUTPUT%" ^
  /win32manifest:"%~dp0app.manifest" ^
  /reference:System.dll /reference:System.Core.dll /reference:System.Windows.Forms.dll /reference:System.Web.Extensions.dll /reference:Microsoft.CSharp.dll ^
  /resource:"%~dp0firewall-ips.txt",ThreatIntelFirewallTool.firewall-ips.txt ^
  /resource:"%~dp0hosts-domains.txt",ThreatIntelFirewallTool.hosts-domains.txt ^
  /resource:"%~dp0hosts-remove.txt",ThreatIntelFirewallTool.hosts-remove.txt ^
  /resource:"%~dp0report-url.txt",ThreatIntelFirewallTool.report-url.txt ^
  %RESOURCE_ARGS% ^
  "%~dp0Program.cs"
if errorlevel 1 exit /b 1

echo Built: %OUTPUT%
exit /b 0
