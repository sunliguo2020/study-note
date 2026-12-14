# StudyNote 希沃任务执行器

通用的 Windows 管理员任务执行器。每次部署可将不同的 `.bat` 或 `.cmd` 文件作为参数传入，
工具负责以管理员权限执行脚本、记录标准输出和错误、检查退出码，并向 WordPress 后台上报任务结果。
防火墙封堵保留为 `--legacy-firewall` 兼容模式；不传 `--task-bat` 时默认仍可运行原防火墙逻辑。

此 Windows 工具会应用从上级目录中的源批处理文件提取的 IP 地址和域名列表。
这些指标未经独立验证，也可能已经过时。
特别是，hosts 列表包含 `github.com` 和其他常用服务的域名；启用此配置期间，
这些域名将解析到 `127.0.0.1`。

## 编译

请在安装了 .NET Framework C# 编译器的 Windows 计算机上运行 `build.bat`。
生成的可执行文件位于 `bin\StudyNoteTaskRunner.exe`。

将一次任务所需的全部文件放入 `TaskPackage` 目录，然后直接运行 `build.bat`：

- 主文件必须命名为 `task.bat` 或 `task.cmd`。
- 可放置配套脚本、配置文件、插件、安装包或可执行文件。
- 编译时目录中的文件会递归嵌入 EXE，目标机无需再上传任务文件。
- 可修改 `TaskPackage\task-name.txt` 设置后台显示的任务名称；不存在时使用主文件名。

希沃集控只需上传编译后的一个 EXE，并部署短参数：

```bat
StudyNoteTaskRunner.exe --quiet --token=<32位API令牌>
```

首次部署带令牌参数，后续可只使用 `StudyNoteTaskRunner.exe --quiet`。

## 运行

推荐方式：执行编译时嵌入 EXE 的任务包。将任务文件放入 `TaskPackage` 后重新编译，
希沃集控只需上传一个 EXE，参数最多通常只需：

```bat
StudyNoteTaskRunner.exe --quiet --token=<32位API令牌>
```

- `--quiet`：隐藏确认框和成功提示。
- 首次部署可使用令牌参数；令牌保存后，后续只需运行 `StudyNoteTaskRunner.exe --quiet`。
- `--embedded-task`：明确执行 EXE 内嵌任务包；通常无需传入，检测到嵌入任务时会自动执行。
- `--task-bat <path>`：可选兼容模式，指定目标机上已有的外部 `.bat` 或 `.cmd` 文件。
- `--task-name <name>`：外部任务模式下可选，用于后台说明；嵌入任务使用 `TaskPackage\task-name.txt`。
- `--task-timeout=<seconds>`：可选，超时秒数，默认 1800，最大 86400。
- `--legacy-firewall`：执行原有防火墙封堵逻辑，不执行批处理任务。

批处理脚本以退出码 `0` 表示成功，非零退出码表示失败。超时会终止脚本并报告失败。
脚本的标准输出和标准错误会写入日志，敏感脚本内容应自行控制。

正常运行批处理任务时会显示确认提示。使用 `--quiet` 可隐藏确认和成功提示。
可执行文件清单仍会触发 Windows 标准的 UAC 管理员权限确认；程序不会绕过 UAC。

使用 `--legacy-firewall` 时，此工具会为所有配置文件启用 Windows 防火墙，只管理其专属
`StudyNote Threat Intel` 组中的防火墙规则，并更新系统 hosts 文件。
该组之外的现有防火墙规则不会受到影响。更新 hosts 文件时，工具会移除与所提供列表
匹配的条目，同时保留无关条目，然后添加带有明确标记的托管区块。
替换 hosts 文件前会创建带时间戳的备份。

此工具不会安装服务、计划任务、启动项或其他持久化组件。运行进度和错误会记录在
`%ProgramData%\StudyNote\ThreatIntelFirewallTool\install.log` 中。进程退出码非零表示
执行失败。如果应用防火墙规则时发生错误，部分规则可能已经更改；重新运行前，请检查
日志和此工具管理的防火墙规则组。

## 上报到 WordPress 后台

启用 WordPress 插件后，在 **设置 → 希沃设备上报** 点击“随机生成并保存新令牌”，再复制 32 位 API 令牌。编译时，[report-url.txt](./report-url.txt) 中的上报地址会嵌入 EXE；URL 不是秘密，修改地址后需重新编译。希沃集控部署使用以下单独文件名：

```bat
build.bat StudyNoteTaskRunner.exe
StudyNoteTaskRunner.exe --task-bat "C:\SeewoTasks\update-system.bat" --task-name "系统更新" --quiet --token=<32位API令牌>
```

首次运行时，工具会将内嵌 URL 和令牌写入 `%ProgramData%\StudyNote\ThreatIntelFirewallTool\reporting.ini`，并限制为仅 `SYSTEM` 和本机管理员可访问，然后静默执行指定任务并上报。后续运行可只传 `--quiet` 和任务参数，继续使用本机已保存的配置。

此方案不会把令牌写入 EXE，但令牌会出现在集控参数中，可能被能查看部署配置的管理员读取。HTTP 不加密请求内容，令牌和设备信息可能被网络中的其他人截获；仅在可信内网使用，条件允许时仍应启用 HTTPS。若令牌曾以 48 位格式生成，请先点击后台按钮轮换为新的 32 位令牌。工具仍支持手动的 `--report-url <url> --report-token <token>` 参数及预先配置 `reporting.ini` 的方式。

批处理任务成功后，工具自动提交设备 IP、MAC、计算机名、工具版本、任务名称、说明和 `completed` 状态；任务异常或脚本退出码非零时会尝试提交 `failed` 状态。工具从希沃管家 32 位注册表视图 `HKLM\SOFTWARE\SeewoServiceIot` 的 `schoolInfo` JSON 读取 `remark` 作为教室备注；注册表信息缺失时备注留空，不影响上报。工具也会分别上报有线和无线网卡的名称、类型、状态、MAC、IP/掩码、网关、DNS 和 DHCP 状态。顶层 IP/MAC 优先采用有线网卡地址，无线网卡即使未连接仍会尽可能包含其网卡信息。上报成功后 WordPress 才会确认接收；成功任务但上报失败时工具以退出码 `3` 结束并记录错误，包括服务器返回的有限长度错误响应。上报错误和响应信息写入日志，不会记录令牌。
