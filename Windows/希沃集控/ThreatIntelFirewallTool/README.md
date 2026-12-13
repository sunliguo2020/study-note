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

启用 WordPress 插件后，在 **设置 → 希沃设备上报** 复制 API 令牌。在每台设备上以管理员身份创建：

`%ProgramData%\StudyNote\ThreatIntelFirewallTool\reporting.ini`

文件内容如下，将地址替换为实际 WordPress HTTPS 域名，并填入后台生成的令牌：

```ini
url=https://<WordPress 域名>/wp-json/study-note-seewo/v1/report
token=<API 令牌>
```

此文件包含可上报的 API 令牌，请限制为仅 `SYSTEM` 和 `Administrators` 可访问：

```bat
icacls "%ProgramData%\StudyNote\ThreatIntelFirewallTool\reporting.ini" /inheritance:r /grant:r "*S-1-5-18:(F)" "*S-1-5-32-544:(F)"
```

配置文件缺失时，工具保持原行为且不发送上报；配置文件存在但格式、HTTPS 地址或令牌无效时，工具会停止执行并记录错误。封堵操作成功后，工具自动提交设备 IPv4、MAC、计算机名、工具版本和 `completed` 状态；封堵异常时会尝试提交 `failed` 状态。上报成功后 WordPress 才会确认接收；成功封堵但上报失败时工具以退出码 `3` 结束并记录错误。上报错误和响应信息写入上述日志，但不会记录令牌。
