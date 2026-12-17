# 希沃一体机任务执行器

### 原理

登录希沃校园设备运维管理系统 ，找到设备管理>软件管控>上传软件



通用的 Windows 管理员任务执行器。每次部署可将不同的 `.bat` 或 `.cmd` 文件放在TaskPackage目录下，
工具负责以管理员权限执行脚本、记录标准输出和错误、检查退出码，并向 WordPress 后台上报任务结果。

## 编译

请在安装了 .NET Framework C# 编译器的 Windows 计算机上运行 `build.bat`。
生成的可执行文件位于 `bin\StudyNoteTaskRunner.exe`。

将一次任务所需的全部文件放入 `TaskPackage` 目录，然后直接运行 `build.bat`：

- 主文件必须命名为 `task.bat` 或 `task.cmd`。
- 可放置配套脚本、配置文件、插件、安装包或可执行文件。
- 编译时目录中的文件会递归嵌入 EXE，目标机无需再上传任务文件。
- 可修改 `TaskPackage\task-name.txt` 设置后台显示的任务名称；不存在时使用主文件名。

当前 `TaskPackage\task.bat` 已设置为教体局下发的
`windows自带的防火墙防“命中自定义威胁情报指标”.bat`，
其中会启动 Windows 防火墙服务、启用所有防火墙配置文件，并按脚本中的规则封堵指定 IP。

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

批处理脚本以退出码 `0` 表示成功，非零退出码表示失败。超时会终止脚本并报告失败。
标准输出和标准错误按 UTF-8 解码后写入本机日志；配置了后台上报时，也会附加到报告的 `message` 字段，最多 900 个字符。脚本不要输出密码、令牌等敏感信息。`.bat` / `.cmd` 文件请保存为 UTF-8 无 BOM 格式；Windows 命令解释器可能会把 UTF-8 BOM 识别成首条命令的一部分。需要输出中文时，在脚本开头切换代码页，例如 `chcp 65001 >nul`。

正常运行批处理任务时会显示确认提示。使用 `--quiet` 可隐藏确认和成功提示。
可执行文件清单仍会触发 Windows 标准的 UAC 管理员权限确认；程序不会绕过 UAC。

教体局原始 BAT 作为嵌入任务直接执行：

```bat
net start mpssvc
netsh advfirewall set allprofiles state on
netsh advfirewall firewall delete rule name="BlockIPRange"
netsh advfirewall firewall add rule name="BlockIPRange" ...
```

执行行为由任务包中的 BAT 决定；工具本身不再另外实现防火墙规则或修改 hosts 文件。

### 原始 BAT 重复执行说明

- 防火墙规则不是直接追加：BAT 开始时执行一次
  `netsh advfirewall firewall delete rule name="BlockIPRange"`，
  会删除名称为 `BlockIPRange` 的现有规则，再按当前 BAT 内容重新添加。
- 因此重复运行不会因前一次运行而累加旧 IP；旧规则先被删除，新规则再按当前脚本生成。
  如果当前脚本中同一个 IP出现多次，则同名规则可能各自保留该 IP 的重复项，
  与本次 BAT 内容一致。
- 原始 BAT 不包含修改 Windows `hosts` 文件的命令，所以多次运行不会重复写入
  或追加 hosts 内容，脚本也不会备份或清理 hosts。

此工具不会安装服务、计划任务、启动项或其他持久化组件。运行进度和错误会记录在
`%ProgramData%\StudyNote\ThreatIntelFirewallTool\install.log` 中。进程退出码非零表示
执行失败。如果任务执行中途失败，任务可能已部分完成；重新运行前请检查日志和任务自身的行为。

## 上报到 WordPress 后台

启用 WordPress 插件后，在 **设置 → 希沃设备上报** 点击“随机生成并保存新令牌”，再复制 32 位 API 令牌。编译时，[report-url.txt](./report-url.txt) 中的上报地址会嵌入 EXE；URL 不是秘密，修改地址后需重新编译。希沃集控部署使用以下单独文件名：

```bat
build.bat StudyNoteTaskRunner.exe
StudyNoteTaskRunner.exe --quiet --token=<32位API令牌>
```

首次运行时，工具会将内嵌 URL 和令牌写入 `%ProgramData%\StudyNote\ThreatIntelFirewallTool\reporting.ini`，并限制为仅 `SYSTEM` 和本机管理员可访问，然后静默执行嵌入任务并上报。后续运行可只传 `--quiet`，继续使用本机已保存的配置。

此方案不会把令牌写入 EXE，但令牌会出现在集控参数中，可能被能查看部署配置的管理员读取。HTTP 不加密请求内容，令牌和设备信息可能被网络中的其他人截获；仅在可信内网使用，条件允许时仍应启用 HTTPS。若令牌曾以 48 位格式生成，请先点击后台按钮轮换为新的 32 位令牌。工具仍支持手动的 `--report-url <url> --report-token <token>` 参数及预先配置 `reporting.ini` 的方式。

批处理任务成功后，工具自动提交设备 IP、MAC、计算机名、工具版本、任务名称、说明和 `completed` 状态；任务异常或脚本退出码非零时会尝试提交 `failed` 状态。

工具从希沃管家 32 位注册表视图 `HKLM\SOFTWARE\SeewoServiceIot` 的 `schoolInfo` JSON 读取 `remark` 作为教室备注；注册表信息缺失时备注留空，不影响上报。

工具也会分别上报有线和无线网卡的名称、类型、状态、MAC、IP/掩码、网关、DNS 和 DHCP 状态。

顶层 IP/MAC 优先采用有线网卡地址，无线网卡即使未连接仍会尽可能包含其网卡信息。

上报成功后 WordPress 才会确认接收；成功任务但上报失败时工具以退出码 `3` 结束并记录错误，包括服务器返回的有限长度错误响应。上报错误和响应信息写入日志，不会记录令牌。
