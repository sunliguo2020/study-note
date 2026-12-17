# 校园希沃一体机集控

此 WordPress 插件接收希沃教学一体机的任务执行结果，并在 WordPress 后台汇总每个 MAC 地址最近一次的状态、IP、设备名、教室备注和上报时间。设备以 MAC 地址作为唯一标识；重复上报会更新最近状态并累计上报次数。插件不负责执行特定任务或自动发现设备；通用的 `StudyNoteTaskRunner` 可执行批处理任务并调用此接口上报。

## 安装和配置

1. 将 `wp-seewoplugin` 目录上传到 WordPress 的 `wp-content/plugins` 目录。
2. 在 WordPress 后台启用 **校园希沃一体机集控**。
3. 打开 **设置 → 希沃设备上报**，复制页面显示的接口地址和 API 令牌。点击“随机生成并保存新令牌”可生成 32 位令牌，旧令牌随即失效。
4. 按照 [Windows 工具说明](../ThreatIntelFirewallTool/README.md#上报到-wordpress-后台) 将 REST API 地址和令牌配置到设备。优先使用 HTTPS；HTTP 仅建议在可信内网临时使用。

## 设备上报 API

- 方法：`POST`
- 地址：`https://<WordPress 域名>/wp-json/study-note-seewo/v1/report`（可信内网也可使用 `http://`）
- 请求头：`Authorization: Bearer <API 令牌>`
- 内容类型：`application/json`

请求示例：

```json
{
  "ip": "192.168.1.25",
  "mac": "00:11:22:33:44:55",
  "hostname": "CLASSROOM-PC-01",
  "status": "completed",
  "tool_version": "1.0.0",
  "message": "Threat blocking completed",
  "remark": "教学楼101",
  "wired": {
    "name": "以太网",
    "description": "Intel Ethernet Adapter",
    "type": "Ethernet",
    "status": "Up",
    "mac": "00:11:22:33:44:55",
    "addresses": [
      { "ip": "192.168.1.25", "subnet_mask": "255.255.255.0" }
    ],
    "gateways": ["192.168.1.1"],
    "dns_servers": ["192.168.1.1"],
    "dhcp_enabled": false
  },
  "wireless": {
    "name": "Wi-Fi",
    "description": "Wireless Adapter",
    "type": "Wireless80211",
    "status": "Disconnected",
    "mac": "00:11:22:33:44:66",
    "addresses": [],
    "gateways": [],
    "dns_servers": [],
    "dhcp_enabled": true
  }
}
```

`ip`、`mac` 和 `status` 为必填项。`ip` 必须是有效 IPv4 或 IPv6 地址；`mac` 支持冒号或连字符分隔；`status` 仅接受 `completed` 或 `failed`。`hostname`、`tool_version`、`message`、`remark`、`wired` 和 `wireless` 可选。网络对象包含网卡名称/描述/类型/状态、MAC、IP 和掩码列表、网关、DNS 及 DHCP 状态。成功时返回 HTTP 200 和 `accepted: true`；参数错误返回 HTTP 400，令牌错误返回 HTTP 401。

配套 Windows 工具从希沃管家注册表的 `HKLM\SOFTWARE\SeewoServiceIot`（32 位注册表视图）读取 `schoolInfo` JSON 中的 `remark` 作为教室备注。注册表值不可用时备注留空，但不影响设备上报。工具会分别上报有线和无线网卡；顶部 IP/MAC 优先采用有线网卡地址，无线网卡信息仍会保留以便查看。

## 后台数据

在 **设置 → 希沃设备上报** 查看每台设备最近一次的任务执行结果。记录按 MAC 地址合并，成功/失败状态会随新报告更新。列表显示教室备注；有线和无线网卡列可展开查看 IP/掩码、网关、DNS、DHCP 和网卡状态；点击“原始上报”列中的“查看 JSON”按钮，可在模态框中查看该设备最近一次发送的原始 JSON 请求体，便于排查客户端字段。原始请求体最多保存 65536 字节，页面仅保留每台设备最近一次的内容，不记录历史请求。上报时间以北京时间显示，底层仍以 UTC 保存；列表默认按上报时间降序，并支持按 IP、MAC 或上报时间升降序排序，每页显示 50 条，并可删除单条设备记录；设备再次上报后会重新出现在列表中。可在列表上方按设备名、教室备注、IP、MAC、任务状态、说明、工具版本或网卡信息查找，并可进一步筛选“任务完成”或“失败”；统计和分页会应用相同筛选条件。点击“导出全部记录为 CSV”可导出所有设备记录（不受当前筛选影响），文件名包含导出时间，CSV 末尾也会附上导出时间。页面统计基于实际上报的唯一 MAC 数量，不预设设备总数，也不推算未上报数量。数据库表为当前 WordPress 前缀加 `seewo_threat_reports`。

## 文件结构

- `seewo-reports.php`：插件入口、常量、激活钩子和数据库表升级。
- `includes/class-seewo-reports-rest.php`：REST 上报接口、令牌校验和上报数据清理。
- `includes/class-seewo-reports-admin.php`：后台页面、筛选排序分页、令牌操作和删除记录。

卸载插件不会自动删除上报数据或 API 令牌，避免误删运行记录。请在 WordPress 数据库备份和保留策略中纳入该数据表。
