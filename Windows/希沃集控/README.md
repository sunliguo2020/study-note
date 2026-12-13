# 希沃教学一体机威胁指标封堵

## 项目背景

用于协助学校处理教体局下发的威胁情报封堵配置，供校内约 154 台希沃教学一体机评估和部署。目录包含封堵工具和 WordPress 上报插件；设备完成或封堵失败后，可将设备信息和结果上报到后台。

## 目录内容

| 文件或目录 | 用途 |
| --- | --- |
| [原始批处理脚本](./windows自带的防火墙防“命中自定义威胁情报指标”.bat) | 教体局下发后整理的脚本，会添加防火墙出站封锁规则并修改系统 hosts 文件。 |
| [2026-12-08 归档文件](./windows自带的防火墙防“命中自定义威胁情报指标”20261208.zip) | 原始脚本的归档副本。 |
| [ThreatIntelFirewallTool](./ThreatIntelFirewallTool/) | C# 程序源码、指标列表、管理员权限清单及编译脚本。 |
| [工具使用说明](./ThreatIntelFirewallTool/README.md) | 编译、运行参数、日志、备份和程序行为说明。 |
| [校园希沃一体机集控插件](./wp-seewoplugin/) | WordPress 上报接口和设备状态后台；启用后按工具说明配置设备端上报。 |

## 编译

在安装了 .NET Framework C# 编译器的 Windows 计算机上运行：

```bat
ThreatIntelFirewallTool\build.bat
```

生成的程序位于 `ThreatIntelFirewallTool\bin\StudyNoteThreatIntel.exe`。程序需要管理员权限；使用 `--quiet` 可以隐藏程序对话框，但仍会显示 Windows UAC 权限确认。

## 部署前检查

**不要未经审核就将名单推送到全部设备。** 指标未经独立验证且可能过时。hosts 名单包含 `github.com` 等常用域名，应用后会将名单中的域名解析到 `127.0.0.1`，可能导致正常服务无法访问。

建议先核对指标来源及有效性，在一台测试设备上运行，确认防火墙规则、hosts 变更、备份和回退方式符合预期，再按学校的授权流程逐步部署。运行日志位于 `%ProgramData%\StudyNote\ThreatIntelFirewallTool\install.log`。
