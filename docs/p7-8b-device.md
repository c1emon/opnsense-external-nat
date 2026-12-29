# P7.8B 单网关管理界面联合验收

2026-12-29 · [设计](p7-1.md) · [本地回归](p7-local.md) · [前一轮原生验收](p7-8a-device.md)

**限定通过。** 在隔离 KVM 来宾上完成有业务映射时的浏览器、Controller、HTTPS、原生 PF 和新流联测。范围为实验资格包、单网关、固定目标、Independent 模式。默认候选包仍为 Unsupported，发布资格待验证。

## 环境与复验方法

- 插件 3607839、Controller fa4e475。沿用 [M4A.4](m4a4-device.md) 的 Nano 26.7 amd64 镜像摘要及官方 plugins 版本，4 vCPU、4 GiB、8 GiB 系统盘。只读介质解包排除 macOS 扩展属性。仅在临时构建副本使用 [M4A.6 资格表](../tests/m4a6/VerifiedBuild.php)，执行 make check、make package、pkg add、pkg check -s，核对安装的资格文件和唯一的每分钟 tick。实验包 0.10.0 SHA-256 为 `f8d2fda24a11043a4772c98f7f1dfaa9b73ffa97350bb25b92d663bc17b4ae65`。
- 管理 LAN 经回环转发，先匹配串口叶证书指纹，再限定 Chromium 信任的公钥。Controller 通过测试 CA 和 opnsense.internal 验证 HTTPS。管理与 WAN 分离，网络命名空间无默认路由。使用 [6d 的 VNET 双栈监听和收据](../tests/m4a6/README.md)。
- 临时 Go 入口复用 Controller 的 lab_fixture、m4_lab 和双栈用例，用独立 Linux amd64 envtest 1.37.0 API Server 与 etcd 启动真实 Manager。通过 Service、NATGateway、NATMapping 和状态回写验证调谐，逐项核对逻辑版本及入口的应用、同步、运行核实状态。各阶段等待独立 PF 与 WAN 核实后放行。本轮使用临时测试入口和浏览器脚本，未部署至常驻 K3s，未覆盖真实 LB、Claim 交接、HA 或正式镜像。
- 管理员具备 Management View、Management Settings、Management Maintenance、Emergency Disable。独立 Management View 账号仅见 Status、Mappings，无紧急停用入口，直接访问 Settings、Maintenance 均为 404。Controller 使用单独的 Gateway Read、Write 账号。

## 原生页面

1. 首次进入 Maintenance 时库未建立，状态读取 503。初始化到 revision 0，注册到 1，确认一次原生全局加载。首次核对忙返回 503，只重试核对，结果 Verified。串口确认 rdr 和 filter 两处父级调用点。
2. Settings 填写 6 条授权规则，启用 IPv4 Static DNAT TCP 的 Ports 共享，实验稳定期 15 秒，巡检间隔 1 分钟。预检无影响，提交后逐字段回读 revision 2，双额度 12/16。已有 4 项时仅将额度调为 14/18，预检无撤销、停止或其他受影响项，提交并回读一致。产品默认值未变。
3. 核对 Status 摘要、额度、巡检时效和采样来源。展开 Mappings 时页面重新读列表，以本次列表的 revision 和 sampleId 对照详情。手动核对后比对 manual 来源、时间、revision 和完整性。Controller 与自动巡检可在两次操作之间发布新样本。
4. 暂停 Manager 后从 Status 紧急停用。标记、持久化、无待撤销风险和页头 Disabled 均确认。Maintenance 解除后未自动开放，4 条 Stopped，用量为 4 条声明、0 个入口，手动核对看到 4 个 Missing，符合停止后对应 PF 规则已撤销的预期。恢复 Manager 后 4 条重新开放，最终撤单验空。

## 数据面与恢复

新建 TCP 连接和 UDP 套接字发送不同标记，核对回显、后端收据及专用 PF 规则。仅统计 WAN 业务探针。

| 场景 | 新流 | 应通且实收 | 应阻断且未实收 | 观察 |
|---|---:|---:|---:|---|
| 静态双栈 | 32 | 15 | 17 | 创建前、四项开放、单撤 UDP6、恢复、紧急停用、解除、Manager 重启恢复、撤单共 8 组。UDP6 重建时另外三项版本不变 |
| IPv6 Firewall | 12 | 4 | 8 | IPv4 DNAT 和 IPv6 Direct 同时开放，2 条 rdr、4 条 pass。直达 IPv6 目标可通，WAN 地址同端口阻断 |
| IPv4 Ports | 12 | 3 | 9 | TCP 56301、56302 共享目标 56301。撤销 56302 后 56301 版本不变。UDP 56301 始终阻断，目标 56302 收据为零 |
| Dynamic 首轮 | 22 | 10 | 12 | 双栈四项、移除 IPv6 地址、原址恢复稳定期、重新开放及撤单 |
| Dynamic 复验 | 8 | 4 | 4 | 锁忙后界面恢复，四项实收，撤单后全部阻断 |
| 合计 | 86 | 36 | 50 | 后端 36 条唯一收据，TCP4、UDP4、TCP6、UDP6 分别为 12、9、8、7 |

Dynamic 首轮使用 10.40.0.2 和 3ffe:6e61:7404::2。移除后者时 IPv6 两项变为 WaitingForAddress，恢复后先显示 Stabilizing，等待期间两条 IPv6 新流均被阻断。重新开放后 IPv6 逻辑版本仍为 67、68，入口版本从 78、81 变为 88、91。IPv4 入口版本保持 71、74。五轮 Controller 测试均以 PASS 结束，分别在 revision 39、54、66、96、115 验空。

## 异常、收尾与边界

- 真实并发下出现短暂 503、EvidenceIncomplete、版本变化和健康状态未确认。连续读取详情时可能需要手动刷新。额外一轮在临时网关持有 6 秒操作共享锁，Mappings 刷新实际返回 503。旧详情保留并标明历史数据，释放后手动刷新列表和详情均成功，同一 mappingId 保持展开且显示 Match。P8B 需量化 HTTPS 与争锁影响。
- 临时脚本初版比较了展开前后的按钮文本，受加减号影响，改为比较 mappingId 后复验通过。另修正脚本将旧列表批次同新详情进行比较的问题。未重复提交加载、停用或配置写入。
- 最终浏览器用量为 0/14、0/18，列表为空，手动核对完整。CLI 确认专用 Anchor 空且无风险，撤回授权与共享，额度归零，revision 116。删除本轮三个账号，关机后销毁临时磁盘、介质、测试程序、管理转发和网络命名空间。复核常驻 K3s Ready、LB 1/1、lab-hold 为 10.90.0.40 Confirmed Protected、一个监听、回显 lab-A，双族转发仍关闭。
- 未覆盖正式容量、升级备份、实机全部迟到响应、全部权限组合及所有异常分支。后续实际外部环境测试需另行授权。
