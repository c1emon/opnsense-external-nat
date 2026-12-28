# M4A.5g 固定后端设备复测

2026-12-28 UTC · [第二轮联合记录](../../external-nat-controller/docs/m4a5-retest.md) · [设备步骤](../tests/m4a5/README.md) · [首轮原始记录](m4a5-device.md)

**第二轮重评后仍未通过。** PPPoE 同址重拨中丢失两处父级调用点，巡检后仍需人工恢复，继续阻断 5g。快速换址时旧 IPv4 入口实收的两条新流不再单独阻断。功能验证仅使用本轮实验包，默认候选的 Dynamic 资格仍关闭。下文时间均为 UTC。

## G01 构建与资格

在 lab-host 内以 QEMU/KVM 运行隔离的 OPNsense 26.7 CE Nano amd64 来宾，使用三块网卡和固定 VNET 后端。插件基线 `8959574`，Controller 仓库基线 `5031621`，官方 plugins 的 `Mk` 和 `Templates` 取自 `79dbe8caaa0445850861a360923566638a10ec7f`。

两个包分别在来宾内执行原生 `make check`、`make package`、安装、`pkg check -s` 和专用 Anchor 验空。仅在独立构建副本中按[夹具](../tests/m4a5/build.sh)替换 [VerifiedBuild.php](../tests/m4a5/VerifiedBuild.php)。切换到实验包后重启 cron，核对 root 每分钟调用 `external-nat inspect`。

| os-external-nat 0.10.0 | SHA-256 |
| --- | --- |
| 默认候选，Unsupported | `3fb8f2380e7f8b5851b18e427d8e6dfeef7d1994b0de8788a233848df83a5622` |
| 本轮实验副本，Full | `5782652595b3b0d20d062ecd0eaf5b40cd0b52b90e981f66eeaf19a6fe7f32ae` |

## G02–G03 地址来源和筛选

隔离 WAN 上观察到 DHCPv4 为 `10.40.0.2` 返回 ACK，DHCPv6 为 `3ffe:6e61:7404::2` 返回 REPLY，已核对两族租约。

在 RA 模式下设置 `use_tempaddr=1`，原生探针同时读到临时和普通 SLAAC 地址，筛选后只保留普通地址。另手动加入 `3ffe:6e61:7404::3`，设置 `pltime 0 vltime 5`。该地址先后处于 `tentative` 和 `deprecated` 状态，两次均未入选，6 秒后已消失。

## G04 空声明与首次开放

本轮未连接 Controller。设备先接纳 IPv4 和 IPv6 各自的 TCP、UDP 声明，随后在两次手动触发的 `newip force` 通知之间观察到一次分钟巡检。

| 时间 | 设备观察 |
| --- | --- |
| 11:42:48 | 接纳四条声明，均无实际入口。 |
| 11:43:40 | 首次触发 `newip force`。 |
| 11:43:41 | 地址开始稳定计时。 |
| 11:44:01 | 观察到分钟巡检。 |
| 稳定计时满 46.89 秒 | 四条入口均未开放。 |
| 11:44:43 | 再次触发 `newip force`。 |
| 11:44:45–11:44:47 | 四条入口陆续开放。 |

本轮观察到稳定满 60 秒后再次通知，随后入口开放。仅凭这段时序无法判断只靠分钟巡检时的首次开放时间。

## G09、G12 事件与巡检

以太网改绑后恢复 vtnet1，主动巡检启动计时，随后只读 PF 和稳定记录。11:54:00 采样时已稳定 23,552 ms，仍验空。11:55:00 采样时已稳定 83,537 ms，至 11:55:05 七个入口全部重建，逻辑版本未变。先读 PF 再查 observe。期间没有管理写入或主动通知。

## G10–G12 单链路 PPPoE

以太网删除、clear、验空后才切换。使用[隔离上游](../tests/m4a5/pppoe/README.md)，在独立网络命名空间运行 pppoe 4.0、ppp 2.5.2 和 dnsmasq，仅用 IPCP、IPv6CP 和 DHCPv6 IA_NA。网关 mpd5 5.9_19，pppoe0 MTU 1492、索引 8。首拨探针实例 6.7.8.13.20，换到 .3 后为 6.7.8.155.537，两次 pppIPv6 均为 true。设备实例只作诊断。上游重建路由后，回送旧地址的 /32 和 /128 均指向新 ppp0。业务结果、端点版本和逐批证据见[联合记录](../../external-nat-controller/docs/m4a5-retest.md)。

### 同址重拨中父级调用点丢失

1. 12:01:53.394 上游停拨。IPv4 消失，内核仍有 ::2，断线后观察到 tentative。12:02:00.352 子锚 rdr 已空，独立验空后才查状态。四条原声明 Paused / LinkDown。
2. 12:02:15 恢复 .2，暂缓发放 DHCPv6。内核仍保留 ::2。12:02:16–18 子锚先出现两条 IPv4，再出现两条 IPv6。12:02:18 系统记下 `External NAT anchor occupied or unreadable, skipping both registrations` 和调用点不可用。12:02:25 才看到 ::2 消失。未将这段残留归为新获租。
3. 设备 `pf` 读取报 Unverified hooks。/tmp/rules.debug 和内核主 NAT、过滤规则均未见 external-nat 调用点。12:02:52 查询后子锚缩至两条 IPv4。12:03:00 分钟巡检后仍未恢复。revision 246，覆盖不完整，d 为 Stopped / RecoveryBlocked。此时 IPv4 两条新流均到达 pppoe0，无后端收据。
4. 核实两对 IPv4 子规则、当前地址和授权、`RuntimeReader::mountable()` 为 true 后，在来宾手动执行 `configctl filter reload`。a/b 恢复 Match，d 仍为 Stopped，端点 240 为 Missing。删除 d 的版本 212 并重新接纳为 250。上述均属人工恢复。

[注册入口](../net/external-nat/src/etc/inc/plugins.inc.d/external_nat.inc)在归属检查不通过时跳过两处注册。本轮证实该分支发生，无法仅凭日志确定当时哪次子规则或存储读取导致判断失败。

### 快速换址与逐址重试

另一次在同一隔离集中器用两个地址轮换，仅一个客户端。12:10:10.431 已采到 .3 和四条旧 rdr。12:10:10.628–629 发往 .2 的 TCP、UDP 到包并各有一条后端收据。12:10:11.569 才采到 rdr 为空。IPv6 回送 ::2 时内核仍持有 ::2，另行记录。详见[快速换址首包](../../external-nat-controller/docs/m4a5-retest.md#快速换址首包)。

**原判据与重评。** 本轮原要求实际换址后从首包起旧址即无收据，据此 IPv4 失败。按[现行换址判据](m4a5.md#实际换址的撤销时序)，两条新流均到达原固定后端，随后观察到旧规则撤净，复测旧址已阻断。该时序与正常检测、执行延迟相符，不据此推定撤销耗时上限。固定后端无法验证真实 LB 的 Claim 持续保护、释放或冲突交接。IPv6 首包时内核尚有 ::2，不能据此判断地址消失后的转发，也未证实残留期间符合恢复条件。

新址满期后的首次开放有一个 IPv4 TCP 端点 330 为 Failed / Missing。退避到 12:12:25 后，12:13:00 分钟巡检换版为 342 并实收。原有另外三个端点保持。分族删除后清空授权与额度，revision 351，验空。
