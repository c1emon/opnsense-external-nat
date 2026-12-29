# M4A.6 隔离设备复验

以下是操作步骤。每轮使用独立的新建 OPNsense 26.7 Nano amd64 来宾。沿用 [5g](../m4a5/README.md) 的三块网卡、介质和管理边界，在该介质清单上加入 tests/m4a6，保留完整的 tests/m4a5。只在来宾内的临时构建目录操作。

```sh
export ENAT_DISPOSABLE_LAB=1
sh tests/m4a6/build.sh
```

保留默认候选和实验包各自的摘要及验空结果。同版实验包只在 lab 副本启用十种组合。共享上限为静态 IPv4 TCP Combined 和动态 IPv6 TCP、UDP Addresses。系统公布的能力还取决于实际授权。

## 6d 固定后端

仅此轮执行以下步骤。无 Controller 写入。WAN 新流来自 10.40.0.1、fd40::1，下一跳指向来宾，换址时需确保新旧入口仍按同一 MAC 送达。每个步骤间核对原生父级与专用锚点、独立源端口的新流及后端收据。每次读取先查原生规则和 `d pf`，再用 `d observe` 或 `d inspect`，区分自主恢复和手工触发。

```sh
sh tests/m4a6/backend.sh
d() { php tests/m4a6/device.php "$@"; }
```

同组两项按 TCP、UDP 排列。目标为 10.92.0.40 和 3ffe:6e61:7403::40，默认端口均为 56301。沿用 /tmp/m4a3.receipts，另用 /tmp/m4a6.56302.receipts 核实 a 的独立 TCP4 目标。

| ID | 入口 |
| --- | --- |
| t、u / v、w | Static 10.40.0.2 / fd40::2 |
| f、g | IPv6 Firewall Direct，入口同目标 |
| h、i、j、s | Static TCP，依次为 .2:56302、.3:56301、.3:56302、.2:56303 |
| a、b | Dynamic 10.40.0.2 或 .3，仅 a 的目标端口为 56302 |
| c、d | Dynamic 3ffe:6e61:7404::2 和 ::3 |

以下表格省略命令前缀 `d`。步骤间检查回执、版本、健康、风险及 PF，拒绝项不应写入。批量删除前核对实际库存。

| 步骤 | 操作与核对 |
| --- | --- |
| D01 | status、pf、原生验空，核实 5 个监听与回程。configure full |
| D02 | apply tuvw，核对双栈双协议各一对 rdr/pass |
| D03 | delete vw，apply fg。仅直达的 IPv6 pass 生效，IPv4 保持。delete tufg |
| D04 | 加入 .3/32。configure addresses、apply ti、apply h 拒绝、delete ti。configure ports、apply th、apply i 拒绝、delete th。configure full、apply thij、delete thij。移除 .3 |
| D05 | configure single、apply a。确认 a 已稳定开放后 apply ts、delete s、apply st。两次均仅 t 报 EntryConflict，a 的端点版本不变，s 到 56301。delete as |
| D06 | configure quota、apply sb，2/1 额度下已稳定的 b 占用，s 等待。apply c 被拒，delete b 后 s 晋级。delete s |
| D07 | configure full、apply abcd。按 [5g 换址](../m4a5/README.md) 依次切换 IPv4 .2、.3 和 IPv6 ::2、::3，观察稳定期、旧址撤净及新版本。恢复初始地址后 delete bcd |
| D08 | apply sf，保留 asf，重载过滤器和重启分别检查。重启后重设环境变量及函数，确认临时文件和 jail 已释放，再重建后端。分开记录静态与动态恢复时间 |
| D09 | busy 在 worker 空闲时短持过滤器独占锁，核实服务 observe 与申请 u 均抛出 FilterBusy、记录与活动规则未变。该检查不经过 HTTP。解锁后重新观察，configure revoke 仅撤动态入口。delete asf |
| D10 | 加入 .3/32，configure full、apply thijsuvw、delete thijsuvw、clear。记录 elapsedMs，含请求与同步后续处理，不等同于纯 PF 加载时间。核实状态、授权、父级、独立新流和原生验空 |

## 6e 正式 LB

每轮新盘从本页开头构建。只允许 Controller 写入映射。每轮使用 `php tests/m4a6/lb.php setup 场景名`，随后按 [5h](../m4a5/README.md#5h-正式-lb) 的流程重载 WebGUI，验证证书与权限。沿用 /root/m4a5-lb 内的临时材料，禁止打印或归档 API 凭据。vtnet2 回程由 setup 设置。验空后执行 `php tests/m4a6/lb.php clear 场景名`，销毁一次性来宾。

| 场景名 | WAN 与能力 |
| --- | --- |
| combined | 初始以太网，setup 自动加 .3。仅 IPv4 Static TCP 56301–56302，Combined，额度 3/2 |
| firewall | 初始以太网，双栈 Static 与 IPv6 Direct，TCP、UDP 56301，无共享，额度 4/4。IPv6 VIP 为 3ffe:6e61:7403::40 |
| dynamic | setup 前先执行 `php tests/m4a5/pppoe/wan.php`，按 [5h](../m4a5/pppoe/README.md) 准备上游并重启。双栈 Dynamic TCP、UDP 56301，仅 IPv6 Addresses，额度 4/6。IPv6 VIP 为 fd88:92::40 |

[本地测试](../local/m4a6.php)仅覆盖临时 SQLite、授权、模拟设备与批次处理。未连接 WebGUI、configd、PF、真实 LB 或 PPPoE。
