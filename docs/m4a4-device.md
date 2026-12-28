# M4A.4 设备复验

2026-12-28 · [本地契约](m4a4.md) · [WAN 与 LB 观察](../../external-nat-controller/docs/m4a4-lab.md)

## 介质和资格边界

OPNsense 26.7 CE Nano amd64，KVM 一次性来宾。压缩镜像 SHA-256 为 `28d5e2f37e40d87468a924e3006ef10e2ddc6de485b85333d9e3958c84d0cb9d`，官方 plugins 构建材料取自 `79dbe8caaa0445850861a360923566638a10ec7f`。插件基线 `9573257`，Controller 样例 `1fee40f`。同版本号不能区分以下两个原生包。

| os-external-nat 0.10.0 | SHA-256 |
| --- | --- |
| 仓库候选，Unsupported，空 profiles | `b58f3030b918a498fc42c89d2c7315d6c39cd3716edf9d2b01953c46845e327a` |
| 本轮实验包 | `df345165707fae8719a4f2203e8b027c798d5a5b662fab7776f1a92e32755daf` |

仅在隔离构建副本的 [VerifiedBuild.php](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/VerifiedBuild.php) 将 `FULL_VERSION` 设为 `'0.10.0'`，`PROFILES` 设为下列单项列表，保留原组合表和所有运行时检查。仓库候选仍关闭资格。此处的实验结论限 IPv4 TCP Static DNAT 共享和同端口独立 UDP，不能扩大到其他共享组合或发布包。

```php
[['family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Static', 'multipleExternalEntries' => ['Combined']]]
```

## 4h 固定后端

沿用 [3g 介质和网卡](m4a3-device.md)及 [WAN 配置](../tests/m4a2/wan.php)。vtnet1 另加 10.40.0.3/32。两棵独立构建树各执行 make check、make package。首次安装候选并核对 pkg check -s、建库、挂载、空 Anchor。空库切换到实验包。按 [VNET 后端](../tests/m4a3/backend.sh) 的监听和收据约定启动，版本检查须对应 0.10.0。禁止在已有业务的网关上使用。

设置 `ENAT_DISPOSABLE_LAB=1` 和指向样例目录的 `ENAT_EXAMPLES`，从构建树逐项执行 `php tests/m4a4/device.php <步骤>`。仅固定盘在本机调用安装后的 MappingService 写映射。每次执行后从来宾外核对专用 Anchor、WAN 回显和 VNET 实收，再进入下一步。[入口](../tests/m4a4/device.php)同时校验声明、回执、版本、用量和运行时。目标均为 10.92.0.40 的 56301。A、B 为 .2 上的 TCP 56301、56302，C、D 为 .3 同两端口，E 为 .2 的 TCP 56303，U 为 .2 的 UDP 56301。

| 顺序 | 观察结果 |
| --- | --- |
| addresses、drop-a、drop-c | 仅 Addresses。A、C 均收发，撤 A 后 C 仍为版本 3，再撤至空。 |
| ports、mixed-denied、drop-b、drop-last | 仅 Ports 放行 A、B。改为同时启用 Addresses 和 Ports，C 被 EntryConflict 拒绝，A、B 仍为 19、16。撤 B 后 A 保留，再撤至空。 |
| combined | Combined，额度 4/3。逆序提交 E、D、C、B、A。A、B、C 开放，D 的逻辑版本 30，无实际版本和成功时间，E 未接纳。D 和 E 原因同为 CapacityExceeded。 |
| promote、shrink | 撤 C 的回执交付时 D 尚未改变。后续独立重算令 D 获得端点版本 43，映射版本仍为 30。再撤 D，A、B 保持 37、34 及原成功时间。 |
| independent、lost | U 独立开放，版本 49。切换到候选包，revision 51、原记录、PF 均不变，能力回到 Unsupported。仅在核对三个实验入口后清空专用 Anchor，巡检只恢复 U。C 被拒，原两条共享声明仍占逻辑和实际额度，运行时为 Missing。 |
| recover、remove、clear | 换回相同摘要的实验包，切换前后仍为 revision 51、仅 U 在 PF。巡检后 A、B、U 版本和原成功时间均不变。三项删除回执均核清撤销。原生 PF 空，emptyVerified 为真，anchorRisk 为假，授权与额度清零。 |

单次来宾内测量从 dispatch 开始。双地址、双端口到回执分别为 898、792 ms。五项混批 1249 ms。撤 C 到回执 128 ms，含后续重算 591 ms。仅用于复查本轮行为，未包含 HTTP 或 WAN 时延，不作为定额。

## 4i 正式 LB

固定盘清至 revision 55 后正常关机。全新盘复核并安装 4h 同一份实验包。挂载时 revision 1，执行 `php tests/m4a4/device.php lb` 后为 2。仅允许 IPv4 TCP Static DNAT Combined，外部两地址的 56301、56302 到 10.92.0.40 的 56301，额度 3/2。按 [M2](../tests/m2/README.md) 在来宾内签发专用 CA 和含 DNS SAN 的 WebGUI 证书。实际 API 身份仅 Read、Write。管理访问和 WAN 分离，控制面独占写入。

[4i 联测](../../external-nat-controller/docs/m4a4-lab.md#4i-正式-lb)通过。两条开放、一条已接纳等待、一条拒绝。缩减后等待项取得端点，保留项版本与成功时间不变。Claim 失效后在 revision 18 核实全部旧声明撤净，换号后重建。再缩至单项，最终 revision 30、用量 0/0，原生 Anchor 空且无风险。

撤销临时 API 用户并回读确认。清空授权和额度后为 revision 31，确认退役后为 32，retiring 为真。记录、事件、孤儿和专用规则均为零。两盘均正常关机并清理，未保留包体、凭据或磁盘。
