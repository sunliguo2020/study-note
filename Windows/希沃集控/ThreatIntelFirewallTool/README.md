# StudyNote 威胁情报防火墙工具

此 Windows 工具会应用从上级目录中的源批处理文件提取的 IP 地址和域名列表。
这些指标未经独立验证，也可能已经过时。
特别是，hosts 列表包含 `github.com` 和其他常用服务的域名；启用此配置期间，
这些域名将解析到 `127.0.0.1`。

## 编译

请在安装了 .NET Framework C# 编译器的 Windows 计算机上运行 `build.bat`。
生成的可执行文件位于 `bin\StudyNoteThreatIntel.exe`。

## 运行

正常运行可执行文件时会显示确认提示。使用
`StudyNoteThreatIntel.exe --quiet` 可在启动后隐藏程序对话框。
可执行文件清单仍会触发 Windows 标准的 UAC 管理员权限确认；程序不会绕过 UAC。

此工具会为所有配置文件启用 Windows 防火墙，只管理其专属
`StudyNote Threat Intel` 组中的防火墙规则，并更新系统 hosts 文件。
该组之外的现有防火墙规则不会受到影响。更新 hosts 文件时，工具会移除与所提供列表
匹配的条目，同时保留无关条目，然后添加带有明确标记的托管区块。
替换 hosts 文件前会创建带时间戳的备份。

此工具不会安装服务、计划任务、启动项或其他持久化组件。运行进度和错误会记录在
`%ProgramData%\StudyNote\ThreatIntelFirewallTool\install.log` 中。进程退出码非零表示
执行失败。如果应用防火墙规则时发生错误，部分规则可能已经更改；重新运行前，请检查
日志和此工具管理的防火墙规则组。
