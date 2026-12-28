# M4A.1d 静态 IPv4 TCP 和 UDP 设备复验

## 构建与资格

2026-12-28 使用两块独立写时复制盘，均从 OPNsense 26.7 CE Nano amd64 官方镜像启动。使用隔离 KVM 来宾的原生 PF、SQLite、configd 和 HTTPS。候选与最终包版本相同，须按下表区分。运行时只检查版本文件中的产品、架构和版本，安装前另核对包摘要。

| 0.7.0 实验包 | lab45 预期与实测 | SHA-256 |
| --- | --- | --- |
| `aa36923` 候选 | `--candidate=0.7.0`，Unsupported | `2fb1365774c3470a5b12ab28bb49b92d00b64d0db6787ec56581ad2555ba7703` |
| 最终 | `--full=0.7.0`，Full | `167020fe6bdbb60680572048049ef4167797aa8264151ab8818b0f9720fb6fe1` |

- `OPNsense-26.7-nano-amd64.img.bz2` 的 SHA-256 为 `28d5e2f37e40d87468a924e3006ef10e2ddc6de485b85333d9e3958c84d0cb9d`。使用官方 plugins `stable/26.7` 的 `79dbe8caaa0445850861a360923566638a10ec7f` 中的 Mk 与 Templates。
- 两次均通过 make check、make package、pkg add、pkg check、建库、登记挂载、重载和验空。最终包已导出并核对摘要，保存在本地忽略路径 `net/external-nat/work/pkg/os-external-nat-0.7.0.pkg`。
- 两次均通过 [lab45、lab44](../tests/p4/README.md#p45)。核实七条 v1 路由、部分写权限与只读限制、配额、token、目标偏差、Restore、停止、独立撤销和 resume。每次回收临时账户。两盘均在各自流程的最后通过 lab46 授权损坏、不可逆退役和提交后两次回读失败复验。
- 最终包仅在 `opnsense` 26.7 与 `os-external-nat` 0.7.0 均为 amd64 时报告 Full。无授权时实测 profiles 为空，仅授权 TCP 时实测只有 TCP。改用最小权限联合账户和两项授权后，严格校验证书的 HTTPS 实测 Read、Write 和 [IPv4 Static DNAT 两项](api.md#p5-静态-ipv4-范围)，每项 `multipleExternalEntries` 均为空。UDP 单独授权和非匹配构建的反例见[本地策略测试](../tests/local/udp-policy.php)。

## 候选固定后端

[设备脚本](../tests/m4a1/device.php)直接调用已安装的插件服务，不接入 Controller。WAN 客户端以独立源端口向 10.40.0.2:56301 发起新流，由隔离 VNET 10.50.0.10:56301 记录并逐字节回显。每个阶段独立采集专用 Anchor 的 rdr 和 pass、插件观察与后端收据。实测 UDP 无 TCP flags，保留协议的 PF 标签和版本不变。映射与端点版本本轮相同。

预期阻断表示 TCP 未建连或 UDP 无应用回显，后端未记录相应完整标记。探针接受拒绝或超时，TCP 未建连时不会写出标记，无法由此推断没有报文到达。

| 操作 | revision | TCP 版本 | UDP 版本 | 新流实收 / 预期阻断 |
| --- | --- | --- | --- | --- |
| 仅授权 | 2 | — | — | 0 / 4 |
| 同时开 | 8 | 3 | 6 | 4 / 0 |
| 撤 UDP | 11 | 3 | — | 2 / 2 |
| 再开 UDP | 14 | 3 | 12 | 4 / 0 |
| 撤 TCP | 17 | — | 12 | 2 / 2 |
| 撤 UDP | 20 | — | — | 0 / 4 |

串口一度超时，恢复后重读同一版本、完整 Match 后继续。最终专用 Anchor 已独立验空。

## 最终包与 LB 联测

首次预检出现 Unknown，复查 revision 56 为 Ready、0/0、保护完整、无事件。一次恢复管理 CA 并撤销 UDP 后，实验客户端连续三次读取 observe 得到 HTTP 503。独立 HTTPS 复查 revision 65 的 status 为 Ready、1/1、保护完整，observe 返回 200，单条 Active，无偏差原因。本次没有能唯一确定失败原因的记录。

为核清中断轮次，另从来宾串口只读复查。

- 00:19:35–41 UTC 的 configd 日志有 1 次 apply（在 :35）、10 次 observe、4 次 check、4 次接口读取和 12 次快照。系统日志在 :39、:40、:41 各有一条操作未确认。至 00:24:25，其后仅见只读操作。00:24:57 再核实 HTTPS、四个 FastCGI 和 configd 监听队列均空，未见残留映射请求。可确认旧请求已结束。
- 核实已安装包、MVC、lighttpd 1.4.85 配置与加载模块。本次请求经 QEMU 直通 TLS，Controller 使用 HTTP/1.1。目录列表模块未加载，HTTP/2 模块不参与该路径。插件异常路径返回 503，不设置 Retry-After。实际传输路径也未配置附加该头。按此判定没有新增 All 或 Write 限制。设备只保留错误和操作日志，没有记录逐次 HTTP 响应头，未抓取原始响应。以上结论仅限本轮部署。

完整复跑使用临时 K3s、Incus OVN 和 LB v0.4.0。目标 10.92.0.40:56301，TCP 与 UDP 共用端口，Service 使用 Local。六组新流的起始源端口依次为 41330、41340、41350、41360、41370、41380。独立核查 PF、WAN 收发与后端标记，24 个新流中 16 个按预期实收，另 8 个符合上述预期阻断判据。

| 阶段 | revision | 已核实的 PF |
| --- | --- | --- |
| 首次一起开放 | 74 | TCP 和 UDP |
| 移除管理 CA、撤 UDP 并重启 Controller，保留两份保护 | 74 | TCP 和 UDP |
| 恢复管理并核清 UDP | 77 | TCP |
| 重开 UDP | 80 | TCP 和 UDP |
| 反向撤 TCP | 83 | UDP |
| 完全撤销 | 86 | 空 |

末态严格 HTTPS 复查 Ready、额度 0/0、保护完整且无事件。插件独立验空后删除联合账户和临时凭据，再运行 lab46 并复查专用 Anchor 为空。两台来宾已关机，实验盘和一次性构建介质已清除，仅保留本地最终实验包。Controller 侧的中断恢复和 Claim 释放证据见 [Controller 联测记录](../../external-nat-controller/docs/m4a1.md)。

## 复测入口

仅限已授权、可销毁的全新隔离来宾。脚本会改写 WAN、加载真实 PF、写入设备数据库。两次构建均只读传入对应版本的 `net`、当前 `tests`、Mk、Templates 和 Controller 的 `contracts/gateway/v1/examples`。不要带入 `work`。按[联测拓扑](../../external-nat-controller/docs/m4a1.md#联测拓扑)连接三块 virtio 网卡，MAC 依次为 `52:54:00:00:77:00` 至 `:02`。从已验证的源码根目录运行。

```sh
export ENAT_DISPOSABLE_LAB=1 ENAT_EXAMPLES="$PWD/contracts/gateway/v1/examples"
sh tests/m4a1/build.sh
```

1. 仅候选盘运行 `sh tests/m4a1/backend.sh`。用 `php tests/m4a1/device.php` 依次传入 `fixed`、`open`、`delete-udp`、`restore-udp`、`delete-tcp`、`delete-udp`。每一步先确认观察结果，再从 WAN 分别发两组 TCP 与 UDP 的 15 字节可打印 ASCII 标记加换行。串口保持已登录 sh，实验宿主的 [pf-console](../tests/m4a1/pf-console) 支持 `rules`、`receipts`、`empty`，分别读 PF、后端收据和验空结论。仅在记录和专用 Anchor 均空后把授权规则清为 `[]`、两项额度归零。
2. 两盘分别按 [P4.5](../tests/p4/README.md#p45) 准备一次性账户、独立测试 ACL 和服务端证书核验。先运行表中对应的 `php tests/p4/lab45.php` 参数，再运行 `php tests/p4/lab44.php`。确认账户回收，移除测试 ACL。候选盘最后执行 `php tests/p4/lab46.php` 后销毁。
3. 最终盘在状态核清后，单独签发实验 HTTPS 证书，创建仅有 Read 和 Write 的临时用户。管理回程经 vtnet0，VIP 经 vtnet2 到 10.51.0.1。执行 `php tests/m4a1/device.php lb` 仅授权 10.40.0.2:56301 至 10.92.0.40:56301，TCP 与 UDP 各占一个逻辑和实际名额。再由 Controller 独占受管写入。所有联合资源已撤销、账户已回收且验空后才能执行退役测试。

本轮只验证隔离单网关上的静态 IPv4 单入口及新流。未覆盖存量连接、升级、双栈、多入口、高可用、物理设备或生产发布。
