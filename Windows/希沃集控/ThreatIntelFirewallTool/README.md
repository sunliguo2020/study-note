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

## 上报到 WordPress 后台

启用 WordPress 插件后，在 **设置 → 希沃设备上报** 复制 API 令牌。可由希沃集控系统统一下发 EXE 和参数：

```bat
StudyNoteThreatIntel.exe --quiet --report-url "http://<WordPress 内网地址>/wp-json/study-note-seewo/v1/report" --report-token "<API 令牌>"
```

工具会先生成 `%ProgramData%\StudyNote\ThreatIntelFirewallTool\reporting.ini`，并将其权限限制为仅 `SYSTEM` 和本机管理员可访问，然后静默执行封堵并上报。若只需预先写入后台配置而暂不封堵，可执行：

```bat
StudyNoteThreatIntel.exe --quiet --configure-reporting --report-url "http://<WordPress 内网地址>/wp-json/study-note-seewo/v1/report" --report-token "<API 令牌>"
```

`--report-url` 和 `--report-token` 必须同时提供；URL 可使用 HTTP 或 HTTPS，并须指向插件上报接口。HTTP 不加密请求内容，API 令牌和设备信息可能被同一网络中的其他人截获；仅在可信内网使用，条件允许时仍应启用 HTTPS。命令行参数中的令牌也可能被有权限查看进程命令行或集控任务记录的管理员看到，应通过受信任的部署通道下发并避免写入公开日志。若不传入这两个参数，工具会沿用已有的 `reporting.ini`；该文件不存在时保持原行为且不发送上报。

封堵成功后，工具自动提交设备 IPv4、MAC、计算机名、工具版本和 `completed` 状态；封堵异常时会尝试提交 `failed` 状态。上报成功后 WordPress 才会确认接收；成功封堵但上报失败时工具以退出码 `3` 结束并记录错误。上报错误和响应信息写入 `%ProgramData%\StudyNote\ThreatIntelFirewallTool\install.log`，不会记录令牌。
