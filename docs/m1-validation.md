# M1 联合验收 · 静态 IPv4 TCP DNAT

**M1 静态契约一致性通过。** 双方在同版场景下分别验证，未进行正式 Controller 对插件的联写。兼容等级仍为 Unsupported。

2026-12-25 · [插件交付判据](requirements.md#7-m1-交付判据) · [Controller 判据](../../external-nat-controller/ROADMAP.md#m1-先验证两端契约)

## 固定输入与方法

开验时双方 main 工作树均干净，分别以 git archive 提取固定提交。测试只取 Controller 的 [v1 样例](../../external-nat-controller/contracts/gateway/v1/examples/README.md)。后续开发提交不在本次结论内。

| 输入 | Git 对象 |
| --- | --- |
| 插件 0.4.5 业务代码 | `6ad02eb557314987b116e08a332ec7c30a17cfab` |
| Controller | `6e0a745d403fdaa9051e7be9c577d33c375656e5`，相对交接的 0d0c054 仅 docs/c3-design.md 变化 |
| Gateway API v1-d2，线上 v1 | `57be50b1d89610d33a3b2da063565d8fc78f7802`，至上述 Controller 提交的 docs/gateway-api.md 和 contracts/gateway/v1 无差异 |
| examples 目录树 | `4f128656e5be83e27b6382c78c5a1093a84a9d82` |

正式客户端连接本地 TLS 替身。允许写入的场景使用 Full 替身，另验 Unsupported。隔离来宾由[原生 HTTPS 探针](../tests/p2/https.php)独立访问。以场景、请求身份、操作和版本关系对照，样例 10 绑定各场景初始 revision。版本可跳号，同一次提交的逻辑版和实际版可相等。只比较同一端的原成功时间，复查时间允许变化。

## Controller 复验

在固定副本使用 Go 1.27.5 和本地依赖，以下均通过。

```sh
export GOPROXY=off
go test -count=1 -v ./internal/gateway/... ./internal/mapping/... ./internal/admission/...
go test -race -count=1 ./internal/gateway/... ./internal/mapping/... ./internal/admission/...
go test -count=1 -run '^TestProbe$' -v ./internal/controller
```

- [TestSharedClient 和 TestDeviceProbes](../../external-nat-controller/internal/gateway/examples_test.go) 各三组通过。前者由测试驱动正式客户端，后者单独发拒绝后直提和过期探针。两种调用序列分开计数。
- [身份与证据](../../external-nat-controller/internal/mapping/evidence_test.go)和[竞争规划](../../external-nat-controller/internal/mapping/plan_test.go)独立验证稳定身份和拒绝项退出竞争。样例 m-a 是占位 ID。未运行 Kubernetes 业务调谐、状态回写或 VIP 交接。
- TestUnsupported、TestProbe 确认不兼容时只复查 capabilities，纯删除也被阻止。真实插件报告 Unsupported，保护信息不完整，changeToken 为空。[插件能力边界](api.md#p2-设备侧目标)与 Full 样例有别。设备本地验空和替身完整保护下的 Withdrawn 分开取证，正式 Controller 不能据此释放真实设备责任。

## 设备复验

本机 Colima 中准备 Ubuntu 24.04 arm64 工具容器后断开 bridge，确认无网络连接、无宿主挂载，仅 lo，再送入磁盘和源码。QEMU TCG，三张 virtio 网卡均为独立 restrict=on 用户网络，无端口转发。使用本机上轮实验保留的 26.7 Mk、Templates 和全新 Nano 原始镜像，压缩镜像 SHA-256 与官方 26.7 amd64 清单一致。只读光盘传入源码和共用样例。验收探针随本记录提交，未改安装源码。

- 外层 PHP 8.3 执行 tests/p21/policy.php 和 tests/p2/unit*.php 全通过。模拟设备、MVC 和内存 PF 只提供反例证据。
- 来宾串口核对 26.7 amd64、三张网卡、默认 LAN/WAN、Web GUI 证书指纹和实验端口。make check、make package、pkg add、pkg check -s 均通过。新建库，启用两个调用点，管理员单独重载后 emptyVerified 为真且 anchorRisk 为假。
- 按[实验步骤](../tests/p2/README.md)使用 vtnet1 两个附加地址、来宾回环 HTTPS 和两个一次性账户。TLS 校验链和主机名。ENAT_SMOKE=1 验证仅 Read 与 Read + Write、空授权、只读 apply 和越权接口查询 403。探针退出回收账户。权限上限另据安装包 ACL 白名单核对，未授予 Settings、普通防火墙或命令执行权限。
- [lab23](../tests/p2/lab23.php) 与 [lifecycle](../tests/p2/lifecycle.php) 通过。相同声明重提 revision 不变，实际加载计数仍为一次，同 ID 改目标返回 IdMismatch。[lab25](../tests/p2/lab25.php) 通过，另一入口缺失时单删不补开，最终保存和删除登记回读失败时分别核实风险、停撤与独立清理。

## 共用场景对照

| 场景 | Controller 正常路径与独立探针 | 0.4.5 来宾 |
| --- | --- | --- |
| create-delete | m-a 预检 Allow。Create 的 Accepted 关联逻辑版，Inspect 分别判定接纳、提交与运行，连续两次 observe 无重复 apply。删除后完整观察满足 Withdrawn | wan 静态 TCP 10.40.0.2:8443 → 10.50.0.10:443。核实 MappingSaved、OpeningStarted、CommitSaved、RevisionAdvanced。单入口 Succeeded 和 Match，SQLite 原声明及匹配标签的 rdr/pass 均可读。删除关联原逻辑版，精确核实 RecoveryBlocked、WithdrawalVerified、DeclarationRemoved、RevisionAdvanced |
| local-denial | m-b 仅 capabilities、check，Deny 后无创建。两种竞争顺序下另一合法申请均获准。独立直提探针得 Rejected | 未授权端口，预检 Deny、直提 Rejected 都是 LocalDenied。mappingVersion 为空，effects 为空。每步持久快照相同，声明和 PF 为空，双用量为零 |
| lost-response | 替身提交后中断响应，客户端得 Unknown。一次 apply 后只发两次 observe 核实原意图，没有重放。独立探针执行过期请求、删除、空删及再次旧建 | 探针主动丢弃成功回执，从 observe 关联原请求。过期批次 409 RevisionConflict，前后 revision、baseRevision、完整映射、逻辑版、入口地址、实际版和 appliedAt 相同。两次删除均持久推进版本，第二次 Deleted、mappingVersion 显式 null，effects 恰为 RevisionAdvanced 和 WithdrawalVerified。旧创建仍 409 |

三组均按身份和副作用集合对照。观察要求声明、运行和风险覆盖完整，无风险，双用量与场景相符。非空时校验 baseRevision < mappingVersion ≤ endpointVersion ≤ revision。删除成功后在下一次 observe 和清理前持锁检查未决标记为空、无持久记录、Anchor 空，避免后续恢复或撤权掩盖残留。

最终版 HTTPS 探针实测 revision 依次为创建删除 83 → 85 → 88，本地拒绝保持 88，丢响应 88 → 90 → 93 → 94。最后两步是删除与空删。首轮通过后，按复审意见进一步核对 SQLite 的完整 entry、baseRevision、mappingVersion、endpointVersion 和 appliedAt，区分缺键与空数组。修订脚本经串口送入并核对 SHA-256 后重跑全部三组，以上数值取自该轮。

### 关联与反例

- check-association 经原生 HTTPS 核实三项，m-a、m-c Allow，m-b Deny / LocalDenied。按 ID 比对决策和原因，不依赖顺序，不漏项、不重复、无额外 ID，预检前后持久快照不变。Controller TestAssociation、TestAssociationExamples 等覆盖乱序、重复、缺失和错误身份。
- apply-versions 由 Controller TestApplyVersions 与插件 [unit23](../tests/p2/unit23.php) 核对。样例以 10 为基准，Accepted 得 11，Unknown 为 null，Failed 关联旧版 8。失败或未确认项借用新版本的反例被拒。通用客户端仅凭请求无法证明任意旧版本归属，须与该 ID 的历史记录核对。
- 另用来宾临时 PHP 探针按 [common.php](../tests/support/common.php) 的 rule 配置双额度各 2。取 check-association 三个候选，先 Create m-a，再同批删除 m-a 并依次提交 m-c、m-b。按 ID 比对，m-a Deleted 关联原版 104，m-c Accepted 关联持久新版 109，m-b Rejected 为 null，无风险，随后 clearLab。未在设备执行 Restore 或模拟整个 apply-versions 响应。

### 流量、历史证据与清理

[traffic.php](../tests/p2/traffic.php) 在同一来宾独立运行。按实验说明建立两组 epair 和两个 VNET jail，临时 opt9 保留未应用的客户端来源阻断草稿。10.41.0.3 到 10.41.0.2:8443 建立前失败，建立后两次新连接均收到 10.51.0.10:443 后端应答。8444 和 VIP 直连失败。显式删除后先验空并确认新连接失败，再撤权。主转换和过滤规则及配置摘要不变。该组换用实验地址，未测存量连接强制终止。

历史复用范围如下，未把历史探针当成本轮通过依据来替代三组重跑。

- [M1.2](m12-validation.md) 的原生保存与自动回退对照、SQLite 中断和异常不重建、进程权限，以及 [M1.3](m13-validation.md) 的逐址事实和读取边界沿用原环境结论。未重演热日志、重启或动态 IPv6。
- [M1.4](m14-validation.md) 仅补充管理员显式拒绝来源和草稿应用前后对照。旧版 v1-d1 回执不作本次勘误依据。[P2.1](p21-validation.md) 和 [P2](p2-validation.md) 提供策略、迟到写入和存储故障背景，本轮不重复全部故障注入。

临时账户、opt9、草稿、两个 jail 及 epair 已移除。最终 revision 114，rules、mappings、risks 为空，双额度和用量皆零，emptyVerified 为真，anchorRisk 为假。health 仍为 Unknown。来宾关机，销毁本轮外层容器与实验磁盘。

## 独立审查与交接

| 审查方向 | 结论与处理 |
| --- | --- |
| 共用契约 | 未发现三场景实现冲突。保留保护信息不完整与历史版本归属的证据边界，补测混合批次 |
| 设备及安全 | 初审发现删除版本、网络参数、撤权顺序和未决标记断言不足。已补强两个探针并复验，复审提出的持久字段和空数组核对也已纳入 |
| 客户端 | 未发现 M1 阻塞缺陷。分开记录正式客户端、测试驱动调用顺序和 C2 竞争规划，未外推为业务闭环 |

未发现需交还双方开发会话修复的 M1 业务缺陷或待协调的协议歧义。插件侧保留 Unsupported 和既有阶段边界。Controller 侧可同步路线图与验收页，标记本次固定基线 M1 静态分测通过。M2 仍需可联调的 Full 构建和独立端到端验收。
