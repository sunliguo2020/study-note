# StudyNote Threat Intel Firewall Tool

This Windows utility applies the IP and domain lists extracted from the source
batch file in the parent folder. The indicators have not been independently
verified and may be stale.
In particular, the hosts list includes `github.com` and other commonly used
services; those names will resolve to `127.0.0.1` while this configuration is
active.

## Build

Run `build.bat` from a Windows machine with the .NET Framework C# compiler
installed. The executable is written to `bin\StudyNoteThreatIntel.exe`.

## Run

Run the executable normally to see a confirmation prompt. Use
`StudyNoteThreatIntel.exe --quiet` to suppress application dialogs after launch.
The executable manifest still triggers the normal Windows UAC administrator
confirmation; it does not bypass UAC.

The tool enables Windows Firewall for all profiles, manages only firewall rules
in its own `StudyNote Threat Intel` group, and updates the system hosts file.
Existing firewall rules outside that group are left untouched. Hosts updates
remove matching entries for the supplied lists while preserving unrelated host
entries, then add a clearly marked managed block. A timestamped backup is made
before the hosts file is replaced.

The tool does not install a service, scheduled task, startup entry, or other
persistence. It records progress and errors in
`%ProgramData%\StudyNote\ThreatIntelFirewallTool\install.log`. A nonzero process
exit code indicates failure. If an error occurs while applying firewall rules,
some rules may already have been changed; inspect the log and the tool-owned
firewall group before rerunning.
