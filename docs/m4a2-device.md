# M4A.2f 双栈静态 DNAT 设备复验

2026-12-28 · [本地验证](../tests/README.md#m4a2-本地范围) · [联测拓扑与 WAN 探针](../../external-nat-controller/docs/m4a2-lab.md)

## 0.8.1 共享 Anchor 回归

在全新隔离盘上用 `1f762ea` 的插件和 `8524b2c` 的[设备用例](../tests/m4a2/device.php)验证。0.8.1 候选包 SHA-256 为 `6555fc50eef780af063a7e30d9ceb9b93c00a471c5b9643f21510d911f86cd0b`。启动盘镜像、Mk、Templates 和三块网卡沿用下文已核对的版本和拓扑。端点顺序为 TCP4、UDP4、TCP6、UDP6。

- 候选盘从空态到恢复 IPv6 的六组操作与 0.8.0 表中前六组一致。失址和恢复各通过原生 configd 发一次 Observe。两份回执均为 revision 22，IPv6 仍为 Paused，端点版本为 9、18。恢复后仅轮询 SQLite，核对原生 PF 四对规则，revision 达到 28，端点版本为 3、6、23、26。逻辑映射版本保持 3、6、9、18。
- 在 return6 后、delete4 前运行 `php tests/m4a2/shared.php`。仅在固定后端候选盘上临时移除内核 IPv4 地址，两项暂停并到达 revision 30。保留内核 IPv6 地址，暂时移除隔离来宾 XML 中的 WAN 静态 IPv6 配置，再恢复内核 IPv4 地址。此时 IPv4 可用，IPv6 事实未知。
- [共享规则用例](../tests/m4a2/shared.php)连续两次通过 configd 观察，等每次脚本退出后复查。IPv4 保持 Paused 和 EvidenceIncomplete，IPv6 报 Unknown，原两对 IPv6 规则、声明及 revision 30 均不变。还原静态配置后，一次 Observe 触发自动重绑，revision 到达 36，端点为 31、34、23、26，WAN 从 40200 开始的八次新流全部实收。
- 改址前至对应观察结束持有巡检 worker 共享锁，覆盖地址检测等待期。用例验证回执内容和后续结果，不测定时巡检延迟或网络上回执抵达的精确时刻。

完成共享规则检查后撤 IPv4，revision 39 仅余 IPv6 两项，撤 IPv6 后 revision 42 验空。清授权后为 43。九组 WAN 共 72 次，46 次按预期实收，26 次按预期阻断，另有 12 次直连无完整标记收据。候选盘通过 lab45（Unsupported）、lab44、lab46，清退后无 Anchor 风险。

## 0.8.1 最终实验包

在另一块重新解压的 Nano 盘上使用 `d012f5e` 构建。两盘均通过 make check、make package、pkg add、pkg check、建库、挂载和重载。最终包 SHA-256 为 `5958526cc5ffc5f17c26b3b116a4a8794c8542986c0cb70a28091ef5593b4760`。来宾、实验宿主和管理机导出件一致。管理机还对比了包中 Snapshot.php 与 mapping.php，均与构建源码一致。导出件只放在本地忽略路径 `net/external-nat/work/pkg/os-external-nat-0.8.1.pkg`。

最终盘通过 lab45（Full）、lab44 并回收测试账户。未启动固定 VNET。核对专用 Read、Write 用户、管理 TLS 和两族精确主机路由。授权为四个静态组合，逻辑和实际额度各 4。设备 revision 56 的初始状态为 Unknown，首次完整 Observe 后为 Ready，空声明、无风险、PF 验空。随后仅由 Controller 写入映射。

[正式 LB 联测](../../external-nat-controller/docs/m4a2-lab.md#081-隔离回归)通过，38 次应通新流全部实收，26 次应阻断新流与 16 次额外直连均无后端标记收据。交还网关时独立复核 revision 92、Ready、观察完整、占用与风险均为零。撤销临时用户并清授权到 revision 93。lab46 退役后复核 revision 105、无临时用户、专用 PF 规则为空、无 Anchor 风险，pkg check 通过。

## 0.8.0 历史资格和构建

在两块独立的全新 KVM 实验盘上构建和安装。两者版本号相同，安装前须另核包摘要。运行时仅核对产品、架构和版本元数据。下表仅指本次实验产物。

| 0.8.0 实验包 | lab45 参数与实测 | SHA-256 |
| --- | --- | --- |
| `926cd17` 候选 | `--candidate=0.8.0`，Unsupported，profiles 为空 | `22a846949d9798a9703dea64ae291baf38c56b03f00a1f77674b6d3432cd5e06` |
| 最终 | `--full=0.8.0`，Full | `2aab7360d4c3fdcc66a1bd88c8942f29128bce0cda14d3010390d5a1abc8b8a4` |

- 两次均使用 OPNsense 26.7 CE amd64 Nano。原始压缩镜像 SHA-256 为 `28d5e2f37e40d87468a924e3006ef10e2ddc6de485b85333d9e3958c84d0cb9d`，Mk 和 Templates 来自官方 plugins `stable/26.7` 的 `79dbe8caaa0445850861a360923566638a10ec7f`。来宾无外联。
- 两次均通过 make check、make package、pkg add、pkg check、建库、挂载、重载与验空。最终包导出后核对摘要，保存在本地忽略路径 `net/external-nat/work/pkg/os-external-nat-0.8.0.pkg`。
- 两次均通过 [lab45 与 lab44](../tests/p4/README.md#p45)，覆盖原生七路由、部分权限与只读限制、配额、变化令牌、偏差停止、Restore、事件和 resume。各轮回收一次性用户。最终包实测无授权时 profiles 为空，只授权 IPv4 TCP 时仅该组合。产品和组合资格见[API 绑定](api.md#p5-双栈约定)。

### 候选盘固定后端

[设备脚本](../tests/m4a2/device.php)直接调用已安装的映射服务，未接入 Controller。WAN 客户端 10.40.0.1、fd40::1 访问网关 10.40.0.2、fd40::2，由独立 VNET 的 10.92.0.40、fd92::40 记录并逐字节回显。均为同族 DNAT，TCP、UDP 共用 56301。每组分别建两次四类新流，对照原生 PF、插件观察与后端收据。表中版本按 TCP、UDP 排列，已撤销或暂停的族记为 —。

| 操作 | revision | IPv4 端点 | IPv6 端点 | WAN 首源端口 | 完整标记实收 / 预期阻断 |
| --- | --- | --- | --- | --- | --- |
| 仅授权 | 2 | — | — | 40000 | 0 / 8 |
| 四项开放 | 14 | 3 / 6 | 9 / 12 | 40040 | 8 / 0 |
| 撤 IPv6 UDP | 17 | 3 / 6 | 9 / — | 40060 | 6 / 2 |
| 重开 IPv6 UDP | 20 | 3 / 6 | 9 / 18 | 40080 | 8 / 0 |
| 移除 WAN 的 fd40::2 | 22 | 3 / 6 | — | 40100 | 4 / 4 |
| 恢复 fd40::2 | 28 | 3 / 6 | 23 / 26 | 40120 | 8 / 0 |
| 撤 IPv4 | 31 | — | 23 / 26 | 40140 | 4 / 4 |
| 撤 IPv6 | 34 | — | — | 40160 | 0 / 8 |

在 40000、40040、40120 组额外使用固定主机路由，经 WAN 直接访问后端四项，TCP 均未建连，UDP 均无应用回显，后端未记录相应完整标记。探针将拒绝和超时都计入预期阻断。TCP 未建连时不会写出标记，这些结果不能证明没有报文到达。开放时实测四对 rdr 和带标签的 pass 规则分别使用 inet 或 inet6，UDP 无 TCP flags。独撤 IPv6 UDP 时其他三项的版本和标签不变。

失址前保存了完整键集和版本。移除地址后实际接口只剩 IPv6 链路本地地址，两条 IPv6 声明均为 Paused，PF 中仅剩 IPv4。此时 IPv6 邻居发现也可能失败，单凭收不到回包无法说明已撤销。恢复地址且通过重复地址检测后，两项 IPv6 端点版本严格递增。两次 observe 和 rebind 均无风险，四个声明和映射版本 3、6、9、18 不变，IPv4 端点版本不变。最后清授权至 revision 35，按上节复验 HTTPS。候选盘通过 lab46 的授权损坏及退役提交后两次回读失败复验，专用 Anchor 为空，正常关机。

### 最终盘与 LB

最终盘未启动固定 VNET。两族 VIP 的主机路由从 vtnet2 分别经 10.51.0.1 和 fd51::1 到达 10.92.0.40 与 fd88:92::40。核实双栈转发和两个 Anchor 挂载，撤下临时测试 ACL，改用独立 Read、Write 用户，通过临时 CA 校验管理证书和主机名。实测四项静态同族 profiles，逻辑和实际额度各 4。revision 56 的首次 status 为 Unknown，GET observe 确认覆盖完整、无映射及风险，再查 status 为 Ready，PF 独立验空。

[Controller 联验记录](../../external-nat-controller/docs/m4a2-lab.md)覆盖双栈 Local Service、管理失联重启、独撤和同址恢复。revision 68 时四项开放，失联期间仍为 68 并保持四份保护。管理恢复后 71 撤 IPv6 UDP，74 只剩 IPv4，80 恢复四项，86 只剩 IPv6，92 撤净。六次 Release 均在核清后完成。64 次 WAN 新流中 38 次原样回显并各实收一次，26 次预期阻断与另 16 次直连 VIP 均为 TCP 未建连或 UDP 无应用回显，后端未记录相应完整标记。源地址在隔离网络内改写。

联测收尾独立复查 revision 92，无记录、事件或孤儿，专用 Anchor 为空。撤销联合账户、核实无临时账户后清授权至 revision 93。最终盘通过 lab46，退役后再次验空，emptyVerified 为 true，anchorRisk 为 false，原生规则输出 0 行。来宾正常关机，已清理两盘、介质、一次性网络及凭据，保留本地最终实验包。

## 复测入口

仅限已授权、可销毁的隔离实验。脚本会写入 WAN 配置和 SQLite 并实际加载 PF。回放 0.8.0 时，候选和最终包的 net 分别取 `926cd17` 和 `d1f1596`，两次的 tests 都取 `d1f1596`。另传入 Mk、Templates 与 Controller 的 contracts/gateway/v1/examples，不带入 work。复测 0.8.1 时，候选和最终盘分别取 `8524b2c` 和 `d012f5e` 的 net 和 tests。lab45 分别传 `--candidate=0.8.1` 和 `--full=0.8.1`。按[联测拓扑](../../external-nat-controller/docs/m4a2-lab.md#复建边界)设 vtnet0 管理、vtnet1 WAN 和 vtnet2 回程，MAC 为 `52:54:00:00:77:00` 至 `:02`。在来宾核验源码后执行。

```sh
export ENAT_DISPOSABLE_LAB=1 ENAT_EXAMPLES="$PWD/contracts/gateway/v1/examples"
sh tests/m4a2/build.sh
```

1. 仅候选盘运行 `sh tests/m4a2/backend.sh`。以下动作均传给 `php tests/m4a2/device.php`。运行 fixed、open、delete6udp、restore6udp，各阶段用 [observe.sh](../../external-nat-controller/experiments/m4a2/observe.sh) 的 fixed 模式复核 empty、all、no6udp、all。每组更换源端口，按表选择 direct。宿主侧 [pf-console](../tests/m4a2/pf-console) 的 rules、receipts、empty 分别读取原生规则、后端收据和验空结果，串口需保持已登录 sh。
2. 运行 before6。复测 0.8.1 时，用外层进程在改址前对 `/var/run/external-nat.worker` 取得 `flock(LOCK_SH)`，保持到对应 device.php 检查结束。恢复地址时也要覆盖 IPv6 重复地址检测的等待期。单独运行 device.php 只能保护进程内的检查。用 `ifconfig vtnet1 inet6 fd40::2 -alias` 移除地址，运行 lost6 验证 v4。再用 `ifconfig vtnet1 inet6 fd40::2/64 alias` 恢复，待地址可用后运行 return6 验证 all。0.8.1 候选另按上文执行 shared.php 并复查 all。最后 delete4、delete6，分别复查 v6、empty。验空后 clear 清授权。
3. 两盘均按 [P4.5](../tests/p4/README.md#p45) 准备临时账户、测试 ACL 与服务端证书核验。无授权时运行 `php tests/p4/lab45.php` 加表中相应参数，再运行 `php tests/p4/lab44.php`。确认测试账户已回收。候选盘在最后运行 `php tests/p4/lab46.php` 退役。
4. 最终盘配置上述路由和最小权限用户，运行 `php tests/m4a2/device.php lb`，核实能力和空态后由 Controller 独占受管写入。联测结束、核实双方清退并撤销临时用户后才能执行 lab46。

本次范围限隔离单网关、静态单入口和新流。未验证存量连接、源地址透明传递、原地升级、Firewall 模式、多入口、动态地址、高可用、物理设备或生产发布。
