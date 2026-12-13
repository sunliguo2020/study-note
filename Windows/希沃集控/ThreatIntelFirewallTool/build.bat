@echo off
setlocal

set "CSC=%WINDIR%\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
if not exist "%CSC%" set "CSC=%WINDIR%\Microsoft.NET\Framework\v4.0.30319\csc.exe"
if not exist "%CSC%" (
    echo .NET Framework C# compiler was not found.
    exit /b 1
)

if not exist "%~dp0bin" mkdir "%~dp0bin"

"%CSC%" /nologo /target:winexe /platform:anycpu ^
  /out:"%~dp0bin\StudyNoteThreatIntel.exe" ^
  /win32manifest:"%~dp0app.manifest" ^
  /reference:System.dll /reference:System.Core.dll /reference:System.Windows.Forms.dll /reference:Microsoft.CSharp.dll ^
  /resource:"%~dp0firewall-ips.txt",ThreatIntelFirewallTool.firewall-ips.txt ^
  /resource:"%~dp0hosts-domains.txt",ThreatIntelFirewallTool.hosts-domains.txt ^
  /resource:"%~dp0hosts-remove.txt",ThreatIntelFirewallTool.hosts-remove.txt ^
  "%~dp0Program.cs"
if errorlevel 1 exit /b 1

echo Built: %~dp0bin\StudyNoteThreatIntel.exe
exit /b 0
