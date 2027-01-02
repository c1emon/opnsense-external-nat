# M5A 插件候选联合验收

## 1.0.2 草稿定向验收

### 第二轮 R4 · bb84610

2027-01-02，**第二轮 R4 在本次定向范围内有保留通过，批准使用原草稿 507368684 发布 1.0.2。** 巡检争锁专项、带业务升级、重启恢复与撤单通过。未重现首轮巡检延期造成的地址连续性中断。结论限于下列制品与隔离环境，生产升级另行安排。

首轮草稿 507178871 的目标和两个附件摘要已核对，基线记录见提交 `0ef53fa`。删除该未公开草稿后，[Actions 53267939168](https://github.com/c1emon/opnsense-external-nat/actions/runs/53267939168) 从 `bb84610b3259721d46b71f684c665cd2f1e9ef32` 生成新草稿 **507368684**。下载后使用作业清单摘要执行 `verify-dist.sh`，包内五个巡检相关 PHP 文件与目标源码逐字节一致。来宾安装前再核对包摘要。

| 附件 | SHA256 |
| --- | --- |
| os-external-nat-1.0.2.pkg | `314acd0dab29efaa049dbcb8abaa3c973100e2d0e7241df755869dea7d5f2cd2` |
| SHA256SUMS | `3023c2aaa1215174d2500bfa588d2dc77e5284ce42c3a795cff48bf5e0cb7e3c` |

#### 发布判断

- **重载期间的读取。** 8 个主动重载轮次中有 3 轮独立 observe 返回 503，其余 320 轮全部成功。设备日志与过滤器锁竞争吻合。取锁预算耗尽时按[接口约定](api.md#兼容等级与退避)报告证据不足，不能确认健康或推断操作未生效。Controller 另有 3 次探测失败，分开统计。保留 500 ms 预算。
- **Controller 调谐。** [首轮对照](#controller-同步告警对照)复现了缓存版本落后导致的调谐失败。正式二进制的 558 条告警无法逐条归因。Controller 1.1.0 会在调谐失败时[撤销进程就绪指标](https://github.com/c1emon/external-nat-controller/blob/v1.1.0/internal/controller/metrics_state.go#L60-L97)并[触发退避](https://github.com/c1emon/external-nat-controller/blob/v1.1.0/internal/controller/engine.go#L89-L115)。持续失败可能延迟变更与撤单，需在 Controller 侧跟进。指标为零的采样占比不能换算为断流时间。
- **放行依据。** 巡检最大采样间隔为 64 秒，低于 90 秒连续性上限。四份 Claim 在全部采样中均受保护，198 次新流回显通过，撤单回执及后续清理均已核实。两项限制保留在发行说明中。若发生持续无法收敛、保护丢失或撤单受阻，须重新评估。

#### 安装与交接

沿用首轮平台、业务和隔离边界。新建 KVM 来宾，OPNsense 26.7 CE Nano amd64、FreeBSD 15.1-RELEASE-p1、PHP 与 php85-sqlite3 8.5.8、os-upnp 1.10_1、miniupnpd 2.3.13,1。使用正式 Controller 1.1.0 Linux amd64 二进制、Kubernetes 1.37.0 envtest、Incus LB 0.4.0 Manager 和内存 Store。两次临时控制面启动未成功，诊断日志显示没有默认路由。显式指定隔离 LAN 通告地址后启动成功。没有添加外网路由。

1. 从 1.0.1 建立四条双栈 TCP、UDP Dynamic 56301 映射及 IGD TCP、NAT-PMP UDP 独立租约。基线在首次重载后核验空锚及建单期间查询时均出现过通用错误，复查通过，未确定具体原因。
2. 暂停写入者与 cron，备份配置和 SQLite，执行 `pkg add -f`、`pkg check -s`、`compare-backup` 和授权、规则比对。升级前后均为 revision 18，授权、持久状态、声明与端点版本、受管四对规则及独立规则清单不变。两个独立调用点计数各 1，miniupnpd PID 不变。cron、configd 运行，Ready、Full、Verified，升级前后六路新流均回显。
3. 新包的 CLI 与管理后端 26 项检查通过。状态锁持有 250 ms 时 CLI status、mappings 分别约 291、411 ms 成功。持续竞争返回 StateBusy 或 FilterBusy，管理状态先遇状态锁再遇 SQLite 竞争约 857 ms 返回 StorageBusy。HTTPS 五项 Gateway 读取和三项管理读取在 350 ms 状态锁下成功，长锁下返回 503。apply、resume 在两类文件锁下约 70–74 ms 返回 503。Gateway 繁忙回复的 revision 为 null、原因为 EvidenceIncomplete，未新增 Retry-After。复查备份一致后恢复 Controller。

#### 持续并发与观测差异

07:58:32 至 08:28:35 UTC，共 1803 秒、328 轮。原生 cron 每分钟巡检，Controller 检查间隔 3 秒，独立客户端并发查询。第 5、46、90、135、180、225、270、315 轮执行全局重载，8 次均成功。以下请求计数不含 Controller，P95 包含失败响应。

| 入口 | 成功数 | HTTPS P95 |
| --- | ---: | ---: |
| CLI status、mappings | 各 328/328 | — |
| 管理 status、mappings | 各 328/328 | 358、344 ms |
| Gateway status | 328/328 | 346 ms |
| Gateway observe | 325/328 | 356 ms |

- **巡检与业务。** CLI 采得 38 个不同的巡检时间戳，最大相邻间隔 64 秒。窗口内设备日志未见巡检失败，revision 保持 18。328 次受管规则文本摘要一致，33 组六路新流共 198 次回显通过。抽样无法证明全程没有中断或规则重写。
- **重载竞争。** 第 135、270、315 轮独立 observe 分别约 634、632、624 ms 返回 503。Controller 另有 3 次 EvidenceIncomplete。设备窗口内 6 条 External NAT 日志均为 FilterBusy，涉及 observe 3 次、interfaces 2 次、check 1 次。无逐请求关联 ID。08:02:40、08:10:50、08:27:19 UTC 的 Gateway 采样分别为 Backoff、GatewayUnknown、GatewayUnknown，下一次采样均在 2 秒后恢复。895 次采样中 892 次为 Gateway Ready 且四项已确认，全部采样均保留四份 Claim 保护。窗口结束无待决轮次，提交失败与写入者续约失败计数均为零。
- **持续告警。** Controller 记录 558 条 `cannot verify controller state`，约每分钟 18.6 条，首轮 905 秒内 299 条，约每分钟 19.8 条。每约 2 秒读取一次指标，891 次中 180 次 gateway_ready 为零。两轮指标采样窗口不同，不能由此判断趋势。首轮模拟对照可复现同类告警，未逐条确认正式二进制中的原因。

#### 巡检争锁与保护

主来宾关机后复制并比对磁盘。副本使用另一组无默认路由的隔离网络，不接 Controller。停用副本 cron，手工触发巡检，确认四个端点和四路回显恢复后，运行安装版 `inspect.php tick`。以下耗时含进程启动和实际执行。过滤器空闲预检独立计时。

| 占用 | 返回与诊断 | 释放后 |
| --- | --- | --- |
| 状态锁约 281 ms | 463 ms，退出 0 | 无待办，时间戳有效 |
| 状态锁跨两轮 | 1553 ms，退出 1，两轮均为 storage / StateBusy，lockSleeps 各 10 | 待办保留，时间戳为空。释放后约 176 ms 恢复 |
| 过滤器锁约 282 ms | 452 ms，退出 0 | 无待办，时间戳有效 |
| 过滤器锁跨两轮 | 6596 ms，退出 1，两轮均为 filter-idle / FilterBusy，lockSleeps 各 0 | 待办和原时间戳保留。释放后约 155 ms 恢复 |

四组试验前后均为 revision 35，声明和端点身份不变，标准输出与错误输出为空。长锁期间库摘要不变，恢复后待办消失。九组查询诊断与临时故障恢复检查通过，使用进程级限制、替身和临时文件。独立临时库另核对停用登记。

真实副本在巡检等待状态锁时发起紧急停用。命令约 89 ms 后退出 1，停用信号已发布。释放锁后巡检退出 0，revision 37、停用持久化、四条声明 Stopped、零端点，受管锚验空。再次巡检后仍为空，两次四路新流均无回显。

#### 重启与撤单

主来宾保持 Controller 在线，08:29:08 UTC 发起关机，复制完成后 08:29:32 重新开机。期间出现 GatewayUnknown。revision 21 时设备 Ready、四条声明仍在、端点为零。恢复实验后端路由和独立租约后，四路业务无回显，两路独立入口正常。08:32:05 采样为 revision 34、四项已确认。正常巡检恢复了端点，未重放业务写入。声明版本和责任标识未变，端点版本更新，六路新流通过。逐一释放独立租约仅影响对应入口。

撤单时四份 Claim 均取得第二代 Released / ReleaseComplete。夹具独立核对对象消失、责任清理和 LB 保护归零。最后一行周期采样仍在撤单中，清零依据后续断言。设备 revision 37，声明、端点、风险和受管规则归零。独立规则清单不变，四路业务停止、两路独立入口可用。再释放租约后六路均无回显。清理临时账户和授权后 revision 38、profiles 为零，受管锚验空。

TestR4、TestR4LB 均 PASS。临时控制面正常退出，两台来宾、临时磁盘、回显进程及八个隔离网络命名空间已清理。本轮不覆盖真实 OVN、公网、生产补丁版本或零中断保证。

### 首轮 R4 · 5249a0e

2027-01-02，**设备定向检查与建单、交接、撤单通过。并发联测有保留，建议暂缓公开。** 发布前需评估一次巡检争锁造成的地址连续性中断，以及 Controller 1.1.0 在高频调谐下的持续状态同步告警。未证明这两项是本次补丁引入的回归。

[Actions 53239402255](https://github.com/c1emon/opnsense-external-nat/actions/runs/53239402255) 的目标提交为 `5249a0edc5651af5d99352534f7e75b24b4dd7d3`。核对草稿 507178871 的附件，升级前在设备上再次核对安装包摘要。基线为下方 1.0.1 正式包。

| 附件 | SHA256 |
| --- | --- |
| os-external-nat-1.0.2.pkg | `0c06638d5371bb69048326506414cb85559af1cbaf010cf6e7cfe85da1e83ae9` |
| SHA256SUMS | `224a84a6f50f7bca03b00175633c95d1b6c9d4986829e59d49fc2df59c31ad0f` |

**环境。** 一次性隔离 KVM，OPNsense 26.7 CE Nano amd64、FreeBSD 15.1-RELEASE-p1、PHP 与 php85-sqlite3 8.5.8、os-upnp 1.10_1、miniupnpd 2.3.13,1。安装包依赖清单的扩展版本为 8.5.14。使用独立 LAN、模拟 WAN 和双栈回显端，无外网路由。Controller 1.1.0（`e136c76`）为正式 linux/amd64 二进制，单进程 VM 模式，使用临时专户、真实 HTTPS、Webhook 和 Kubernetes 1.37.0 envtest。LB 0.4.0（`9094364`）运行 Manager 和 Reconciler，使用内存 Store 和临时控制面中的模拟 LB 身份。无常驻集群、真实 OVN、生产网关或公网流量。

#### 带业务升级与重启

1. 在 1.0.1 建立四条 56301 Dynamic 声明，覆盖 IPv4、IPv6 各 TCP 和 UDP。额度 4/4，稳定期 60 秒，巡检间隔 1 分钟。确认四份 Claim 受保护，另建 IGD TCP 45679 和 NAT-PMP UDP 45680。升级前后分别新建六路连接或请求并核对回显。
2. 停写、暂停 cron、备份原生配置并执行 `backup`、`verify-backup` 和 `compare-backup`。核实旧版及摘要后执行 `pkg add -f /mnt/os-external-nat-1.0.2.pkg`。安装版本及文件校验通过，原生 cron 恢复、configd 运行。两轮升级各自保持 revision 18、19，SQLite v11 全部逻辑状态、授权导出、受管四对规则和独立转换清单不变。未重新登记、初始化或手工重载。Full、Ready、Verified，独立调用各 1，miniupnpd PID 不变。
3. 首轮在恢复 Controller 前重启网关。四条声明保留，revision 22 时端点为零，均报告 Stabilizing。此时网关 Ready，四路业务无回显。恢复临时测试后端路由、重建两条独立租约。下一分钟巡检后 revision 35，四个端点、六路新流恢复。旧夹具从 API Server 读到尚未刷新的 NATMapping Ready 状态，此时网关状态仍为 revision 18。夹具将旧端点证据与设备新端点比较，报 `wrong endpoint` 退出，未完成撤单。该轮不能算作完整交接。
4. 在全新临时环境重跑。修订后的夹具在写入者更换后等待新的网关观测、无未决轮次、版本和四个端点证据一致，再执行原有严格断言。第二轮在换包后直接恢复 Controller，revision 19，声明版本、端点版本、Claim 及责任标识不变。

#### 查询竞争对照

在两版同一组四条存量映射、revision 18、无后台写入的条件下，分别核对 CLI、原生管理后端和 HTTPS 返回。每种组合各做一次，以下不是生产失败率估计。

| 条件 | 1.0.1 | 1.0.2 |
| --- | --- | --- |
| 五个 Gateway 读及管理 status、mappings、detail，无竞争 | 8/8 HTTP 200 | 8/8 HTTP 200 |
| 上述 8 项遇短时状态锁，另测 check、observe 遇短时过滤器锁，持锁 350 ms | 10/10 HTTP 503 | 10/10 HTTP 200 |
| 同组持锁 1050 ms | 10/10 EvidenceIncomplete | Gateway 7 次 EvidenceIncomplete，管理 3 次 StateBusy，均 503 |
| 先释放过滤器锁，状态锁持续占用 | observe 约 73 ms 失败 | observe 约 577 ms 失败，CLI mappings 约 539 ms 报 StateBusy |
| apply、resume 分别遇两种文件锁 | 4 次立即尝试失败 | 4 次 503，约 75–79 ms，未自动重放 |
| SQLite 独占 | CLI 通用错误，管理 EvidenceIncomplete | CLI 和管理均为 StorageBusy，Gateway status 保持 503 |

500 ms 只约束取锁。1.0.2 的 CLI 遇 250 ms 短锁成功，长锁时退出 1、stdout 为空，stderr 区分 StateBusy 和 FilterBusy。管理后端先等状态锁再遇 SQLite 独占时约 807 ms。CLI 与管理用例核对库摘要，HTTPS 组结束后再次 compare-backup 通过。Gateway 繁忙响应保持 revision 为 null、EvidenceIncomplete，无新增 Retry-After。管理界面覆盖实际页面调用的 HTTPS 后端，未在网关上操作浏览器。

独立副本中，在读请求等锁期间由夹具通过安装版 StateStore 推进 revision。此时过滤器锁可以独立取得。check 返回 409 RevisionConflict，管理详情返回 409 StaleRevision。status、observe、管理状态读取新版本。上述对照不能确定生产现场旧版偶发失败的具体原因。

#### 独立副本故障与恢复

从关机磁盘复制，使用隔离网络，不连接 Controller。按场景重置副本。故障注入时停用来宾 cron，使用安装版库、CLI 和真实 PF。夹具构造的待撤任务及异常标记只用于验证恢复分支，保持生产处置边界，禁止用清空锁文件代替恢复。

- **诊断。** 逐项检查正常、锁文件及过滤器文件不可访问、库不可读、证据缺失、运行取证失败、未分类异常、回退标记异常、损坏库。访问限制使用进程级 open_basedir，证据缺失使用空缓存，运行失败和未知异常使用子进程替身。异常标记与坏库使用临时文件，结束后核查原文件 inode、摘要和声明。按适用入口分别检查 CLI 的退出码、stdout、stderr、管理后端和送往日志的脱敏内容。另在系统日志核实实际停用待撤和取证失败类别。未对所有模拟故障逐项检查系统收录。
- **普通撤销。** 登记 IPv4 TCP 待撤任务后，回退字段异常叠加其他异常、映射或端点版本不匹配、未解决的同伴标记时，retry 与 inspect 都保留原规则。仅回退字段异常时，巡检移除该端点，保留任务及标记。另一轮单独对照，HTTPS status 与管理 status、mappings 查询后仍有四对规则。随后 observe 返回 503、EvidenceIncomplete，响应的 revision 为 null。独立回读确认规则已从四对减至三对，数据库 revision 59、待撤记录及异常标记未变。新流仅 IPv4 TCP 失败。503 不能证明 PF 没有变化。
- **局部撤权。** 临时允许 IPv6 TCP 使用第二个地址，稳定后实测新流。夹具在两把锁内用 saveDeclaration 登记新增端点退出，附匹配的限制标记和异常回退字段。巡检后新增地址无回显，原 IPv6 TCP、UDP 与 IPv4 UDP 均可用。该项只验证已登记任务的恢复，未覆盖管理页面提交。
- **紧急停用。** 持有状态锁并启动 mappings 后，停用 CLI 在约 124 ms 退出 1，停用意图已发布，尚未写入数据库。释放锁后核实持久停用、无待撤、无受管规则，四路无回显。另用独占过滤器锁阻断首次撤销，约 53 ms 后返回 FilterBusy，停用已持久化，三条旧入口仍可通。夹具在确认持久化后模拟信号丢失并注入异常回退字段，巡检撤净专用 Anchor 中三对规则，保留三项任务及标记。结束注入并复核后待撤归零。
- **原生重载与停用重叠。** 在 configctl filter reload 实际持锁期间调用停用，约 168 ms 后报告 FilterBusy，停用已登记，仍有三项待撤。后续受管规则和待撤均清零，新流无回显。该次主表生成跳过两处挂载，管理核验 Mismatch，巡检报告 EvidenceIncomplete。确认子规则为空后在副本协调第二次原生重载，恢复 Verified，停用保持，未重新开放。
- **换址与缺失规则。** 放行第二个测试 IPv6 地址后切换 WAN。约 45 秒时仍为 Stabilizing，新旧地址均无回显，IPv4 UDP 正常。约 65 秒时再次巡检，新地址 TCP、UDP 可用，旧地址仍无回显。另一轮仅清空自有 Anchor，四路均无回显。首次巡检恢复四对规则和新流，健康暂为 Unknown，再次巡检为 Ready，revision 52 不变。
- **可见冲突。** 仅在停用、受管规则清空的副本加载合成主表。用安装版读取真实 PF，IPv4 直接 DNAT、IPv6 Firewall 原入口和转换后目标均为 AdminConflict，相邻无冲突端口为 Clear。

#### 持续并发与自动恢复

第二轮从 03:36:39 至 03:51:44 UTC，共 905 秒。Controller 持续调谐，原生 cron 每分钟触发巡检，165 个周期并发访问管理与 Gateway 接口、执行 CLI 并抽查受管规则。原生 `configctl filter reload` 分别在第 5、46、90、135 轮执行。以下独立客户端统计不含 Controller 自己的请求。

| 入口 | 成功数 | HTTPS P95 |
| --- | ---: | ---: |
| CLI status、mappings | 各 165/165 | — |
| 管理 status、mappings | 各 165/165 | 376、341 ms |
| Gateway status、observe | 各 165/165 | 291、289 ms |

四次重载均成功。17 组各六路新流共 102 次回显通过。每轮采集的受管规则文本摘要一致，结束复核受管与独立转换清单均与升级前一致，miniupnpd PID 未变。该采样不能证明重载期间零中断或从未重写相同规则。

**独立请求成功不表示 Controller 全程正常。** 03:44:47、03:49:00 设备分别记录 observe、gateway snapshot 因 StateBusy 未确认，Controller 各报告一次 EvidenceIncomplete。两次对应的 Kubernetes 采样均短暂出现 GatewayUnknown。无法仅凭日志确定持锁者。

03:50:00 设备记录 `inspection deferred (StateBusy)`。采样间隔超过 [90 秒连续性上限](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/AddressHistory.php#L9)。03:50:30 Controller 记录一次 RevisionMismatch。revision 从 19 变为 20，四条声明均报告 Stabilizing。Gateway status 仍为 Ready，而管理状态为 Degraded，Kubernetes 中映射状态为 Degraded，已确认数降到 2，四份 Claim 仍受保护。独立 observe 核实四个原端点仍为 Match，六路新流复测通过。03:51、03:52 巡检后，03:52:03 采样已为 revision 21、四项确认及 Ready。声明和端点版本保持原值。全程未人工重放业务写入。

窗口内另有 299 条 Controller 状态同步告警。窗口后段每约 2 秒采集一次 Controller 指标，80 次中 17 次 gateway_ready 为零。结束时无待决操作、写入者续约失败或提交失败。该现象需要独立跟进，不能用最终 Ready 抵消过程中的告警。

#### Controller 同步告警对照

正式二进制输出的 `cannot verify controller state` 是归一化后的调谐错误，不能等同于 Gateway HTTP 失败。夹具将 CheckInterval 设为 3 秒。为区分网关取证与 Controller 本地同步，另在 macOS 使用两个临时 envtest、Controller 1.1.0 标签源码和模拟 HTTPS 网关各做 120 秒稳态检查。

| 模拟网关 | 每种读取成功数 | 调谐告警 | 探测失败 | Kubernetes Ready 且四项已确认、四份 Claim 受保护 |
| --- | ---: | ---: | ---: | ---: |
| 固定 runtime.checkedAt | 37 | 0 | 0 | 60/60 |
| 按秒更新 runtime.checkedAt | 77 | 42 | 0 | 60/60 |

第二组在临时测试副本记录错误位置，42 次均为 [consistency.go](https://github.com/c1emon/external-nat-controller/blob/v1.1.0/internal/controller/consistency.go#L42-L43) 检出 NATMapping 的缓存版本与直读 resourceVersion 不符，[reconcile.go](https://github.com/c1emon/external-nat-controller/blob/v1.1.0/internal/controller/reconcile.go#L228-L229) 返回 errSync。该组 13 次指标采样中一次 gateway_ready 为零。两组都完成撤单。插件 1.0.1 和 1.0.2 使用相同的 [PF 取证时间生成逻辑](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/PfObservation.php#L238)。该对照能复现同类告警，不能逐条解释未插桩的正式二进制日志，亦不能推算生产调谐频率。

#### 在线重启与撤单

持续测试结束并恢复稳定后，保持 Controller 运行，重启网关。期间先后观察到 GatewayUnknown 和映射 Pending。revision 24 时四个端点为零，四路无回显。恢复临时后端路由并重新建立独立租约，03:54:03 UTC 核实 revision 37、四项确认。声明版本、Claim 和责任标识不变，四个端点版本更新。六路新流通过。单独释放 IGD 或 NAT-PMP 时只有对应入口停止回显，重新申请后恢复。

Controller 撤单后，四份 Claim 以第 2 代 Release 收到 Released / ReleaseComplete。夹具逐份核对回执、等待对象消失，验证 NATMapping、责任 Secret、Claim 与 LB 保护归零。周期采样只在可读取 NATMapping 时写行，删除后不再产生记录。最后一行仍有 Claim，清零结论依据后续独立断言。设备 revision 40 时声明、端点、受管规则、风险和待撤均为零，两条独立租约仍可用，第三方清单不变。再释放两条租约，六路均无回显。清除临时账户和授权后 revision 41、profiles 为空，验空通过。

第二轮 TestR4 和 TestR4LB 均 PASS，控制面正常退出。已销毁两轮临时网关、故障副本、临时控制面及隔离网络。夹具通过只覆盖上述业务断言，并发采样与告警另列。未验证真实公网、生产补丁版、真实 OVN、双副本选主、重载零中断或完整灾难恢复。

## 1.0.1 草稿定向补验

2026-12-31，**多 Anchor 共存和受管撤销业务场景限定通过。** [Actions 52897328674](https://github.com/c1emon/opnsense-external-nat/actions/runs/52897328674) 的目标提交为 `29d003aa07a76638a66e257fb40aca8610ce737b`。下载草稿 504882400 和 Actions 产物，分别运行附件检查，两个目录内容逐字节相同。验收后于同日公开[正式版](release.md#101-正式发布)。复核标签和附件 ID，公开下载的两份文件与原草稿逐字节一致。

| 文件 | SHA256 |
| --- | --- |
| os-external-nat-1.0.1.pkg | `061ea3683fb1c4b8ae91d49cb53a70f05d908622dfeca45463561bb20ab9c395` |
| SHA256SUMS | `cfc850e3c20a910384df5c518516033999a264e248b6113890af42eec0eb7da4` |

**环境。** Incus dev 的 lab-host 内一次性 KVM，OPNsense 26.7 CE Nano amd64、FreeBSD 15.1-RELEASE-p1、PHP 8.5.8。包 ABI 为 FreeBSD:15:amd64，清单中的 php85-sqlite3 版本为 8.5.14。在隔离网络中使用 os-upnp 1.10_1、miniupnpd 2.3.13,1 和独立回显端。miniupnpd 拒绝将私网地址用作公布地址，改用模拟公网地址。流量仍从无默认路由的测试 WAN 发往私网接口，未接入公网。

**配对。** [Controller 1.1.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.1.0)（`e136c76`）采用官方 linux/amd64 二进制、VM 配置、短期专用 SA、HTTPS Webhook 和真实网关 HTTPS。使用临时 Kubernetes 1.37.0 envtest API Server 与 etcd。LB v0.4.0（`9094364`）运行 Manager 和 Reconciler，使用内存 Store 与模拟 LB 身份。未连接常驻集群。

1. **升级。** 从已核验的正式 1.0.0 启动，登记并挂载专用 Anchor，配置静态授权、共享及额度 3/2，无存量映射。启用独立邻居后，主表 RDR 与 Filter 均为 external-nat 在前。旧版验空失败，巡检报告 Degraded 和 EvidenceIncomplete。建立真实 IGD TCP 与 NAT-PMP UDP 租约，核验新流，保存原生配置、私有目录下的 SQLite 备份和 PF 清单。普通 `pkg add` 返回成功但保留旧版，改用[同格式换包步骤](p8c.md#同格式升级)。检查安装版本、文件、cron 和 configd。未重新登记或手工重载，compare-backup 确认 revision 2 和逻辑状态未变，巡检后配置导出相同，Full、Ready、验空通过。miniupnpd PID 及转换清单未变。
2. **建单与重载。** 更换为联测授权后创建两项协作映射。两项均 Ready，Claim 为 Reserved / Protected。原生 `configctl filter reload` 前后 revision 11，受管两条 RDR、两条过滤规则及第三方转换清单一致，miniupnpd PID 未变。管理核验为 Verified，独立 RDR、Filter 调用各 1。各检查点重新发起 TCP 连接和 UDP 请求。

| 检查点 | 受管 56301 TCP / UDP | IGD 45679 TCP | NAT-PMP 45680 UDP |
| --- | --- | --- | --- |
| 升级前、升级后未建单 | 均无回显 | 通过 | 通过 |
| 建单后、原生重载后 | 均通过 | 通过 | 通过 |
| 单独释放 IGD | 均通过 | 无回显 | 通过 |
| 恢复 IGD 再释放 NAT-PMP | 均通过 | 通过 | 无回显 |
| 恢复两项租约 | 均通过 | 通过 | 通过 |
| Controller 撤单 | 均无回显 | 通过 | 通过 |
| 释放剩余租约 | 均无回显 | 无回显 | 无回显 |

3. **责任交接。** 租约重建后第三方规则顺序变化，规则集合相同。受管撤单前后重建的租约清单逐行一致。两个 Claim 均以第 2 代 Release、Released / ReleaseComplete 删除，请求标识和观测代次匹配。映射、Claim、责任 Secret、LB 保护、未决操作及清理风险归零。撤出协作源策略后 requester 回到 none。停写，清理临时 API 账户和授权。
4. **真实 PF 反例。** 此时才加载合成主表。匿名内联块的局部 `*` 允许挂载和验空，重复 RDR 或块内 `../*` 被拒。移除主表调用后，专用名短暂存在期间不判缺席。名称消失后，块内 `../*` 仍阻止缺席核实，局部 `*` 则通过。直接 IPv4 DNAT、IPv6 Firewall 原入口和转换后目标冲突均为 AdminConflict。恢复原生主表，最终 revision 15、Ready、Verified，额度与用量均为零，双方验空。

**异常和范围。** 接入、重载附近及撤单时观察到短暂健康未知，Controller 记录 13 次调谐未完成。重载附近出现 GatewayUnknown 和 MappingImpaired，约两秒后恢复，两项 Claim 仍受保护。未确定单一原因。临时 Go 夹具在业务核验及停写完成后等待 API Server 退出超时，退出码 1。随后确认相关进程退出，销毁临时网关、控制面、网络和介质，常驻 K3s 仍在运行。不能将夹具报告为全程成功。本次不覆盖旧映射自动恢复、同端口抢占、真实 OVN、IPv6 业务流量、重载零中断、生产平台补丁版或完整回滚。

## 1.0.0 历史验收

2026-12-29，**原候选在一次性隔离实验室按最低方案限定通过。** 配对 [Controller 8c9bd07](https://github.com/c1emon/external-nat-controller/blob/main/docs/m5a.md)。12 月 29 日仅覆盖同版换包和同格式恢复，当时未验证跨版本迁移、其他平台、生产容量或远程草稿制品。草稿实测见[最终制品定向补验](#最终制品定向补验)。

### 候选基线

插件 `49b1a8d`，OPNsense 26.7 CE Nano amd64 KVM，FreeBSD 15.1-RELEASE-p1。使用 `scripts/release.sh build 1.0.0` 构建并核对安装包，保留原始 VerifiedBuild。`os-external-nat-1.0.0.pkg` 的 SHA256 为 `bea8da971dffd63a862dc3e650c6ccdc5de19617601ca8ddffffea5679196e81`。

核对 Full、初始无授权和额度 0/0。实测额度 4/4、六个 profiles，沿用 [P8B](p8b-device.md) 单批 8 项、16384 字节、读 10 秒、写 30 秒。四个管理页面加载成功，变更由本机命令执行，角色与页面操作见 [P7](p7.md)。

### 核心流程

1. Controller 经真实 HTTPS 写入，核对 PF、双栈 TCP/UDP 新流和阻断反例。LB v0.4.0 使用真实 Manager 和 Reconciler，watchLB 内存 Store 替代 Incus，未重测 OVN。
2. 按 [P8C](p8c.md) 独立检查在线备份和停用副本，隔离写者，同版换包前后比较状态和规则。VM 接管后切换 IPv6 Firewall，紧急停用，核实空锚与新流阻断，再解除并由 Controller 恢复。
3. 停写、断测试 WAN、备份并准备停用副本。停用活动库、验空，停 cron、configd 并断管理回程。双锁内确认两库已停用、声明与版本一致、无补记和停用请求，保留旧目录再换库。重新停用并清除旧观察和稳定证据。恢复巡检与管理，先确认不可用，再解除并核实 Ready 和 PF，最后接通隔离 WAN 验证新旧入口。
4. 冻结后带保护退役，验证新流阻断，撤单验空。集群侧独立核清 Claim、Gateway 和交接后停写、撤账号、移除调用点。首次 RemovalUnconfirmed，等待旧状态自然过期后两次核实 localRemovalVerified。设备不能证明 controllerHandoffVerified。比对备份后仅卸载插件，确认 PF 启用、专用锚消失、SQLite 保留，清理临时资源。

### 最终制品定向补验

**2026-12-30，1.0.0 草稿在一次性隔离环境限定通过，[正式版](release.md)沿用同一插件包。** 使用 [Actions 52635485295](https://github.com/c1emon/opnsense-external-nat/actions/runs/52635485295) 草稿 503164404（`a038648`），配对 [Controller 5fb8a39](https://github.com/c1emon/external-nat-controller/actions/runs/52635476214) 草稿 503184479。附件与 Actions 产物一致。

| 对象 | SHA256 |
| --- | --- |
| 插件 SHA256SUMS | `a6b35f3384bb57c769a2f1e9a8ad8c8fa1487c54e503aa67f437f40bb4dd3bb6` |
| os-external-nat-1.0.0.pkg | `173daf946069875a358e38a9202a0eb529e909ab739b70d9520675273a7e3bb8` |
| Controller SHA256SUMS | `ebaba58459ddb1f3f209920c7047e7d1d1b19c9767799323ac30348a24575dce` |

1. 在 OPNsense 26.7 CE Nano amd64、FreeBSD 15.1-RELEASE-p1 原样安装，pkg 校验通过，控制台报告 Full、零授权和零额度。设备 php85-sqlite3 为 8.5.8，包清单记录 8.5.14。包注解 product_hash 为 undefined、product_tree 为 mismatch。本轮未阻止安装或运行，来源以构建记录和摘要为据。
2. 未注册空库在线备份与独立比对通过。隔离换入停用副本，重置观察证据。夹具注入回退标记，解除停用和退役均返回 PendingOperation。确认回退后仍停用，单独解除后注册，重读确认空锚。未注册时紧急停用曾返回 EvidenceIncomplete，须读回状态并独立核查挂载。
3. 额度 4/4、六项初始授权，使用原批次和超时。真实 HTTPS、PF、双栈新流及 VNET 回显验证 DNAT 与 IPv6 Firewall 双向切换、单协议撤权和 Dynamic UDP 换址。端口偏差由夹具注入事件记录，未实际投递至错误目标。未核清事件时拒绝退役。Controller 在设备完成 Resume 后丢失应答，重连后核清原操作。
4. 两项 Claim 保护下停写、隔离，同版换包保留 revision 82、声明和两条转发规则。准备停用副本 83，活动库停用至 84。停巡检、双锁下核对两库声明、版本、限制及空锚，保留旧目录再换入副本。重新停用并重置证据至 86。核实 Controller 不可用项及保护仍在，显式解除后恢复两项 Ready，再接通测试 WAN 核对实收。
5. 全局冻结，清理期间保留 Claim 并核清写者。永久退役 93 → 95，六条路径阻断。新任期核清至 98，集群侧完成交接。撤账号、去挂载至 99。首次操作未确认，读回注册已关闭，旧锚名称仍在，verify-uninstall 返回 RemovalUnconfirmed。未重复重载或强清连接。名称消失后两次核实 localRemovalVerified，集群侧另证交接。备份比对后仅卸载插件，确认 PF 启用，名称、调用点和定时项消失，SQLite 保留，六条路径仍阻断。

[Controller 侧记录](https://github.com/c1emon/external-nat-controller/blob/main/docs/m5a.md)涵盖两种部署、Claim 交接及证据限制。Incus 使用内存 Store，实际转发由独立 VNET 后端验证。临时环境已清理。仅证明同版本换包、v11 同格式恢复和上述平台范围。未触发原生 XML 损坏，未回滚已退役设备，未重跑完整界面权限矩阵、真实 OVN 或生产容量测试。
