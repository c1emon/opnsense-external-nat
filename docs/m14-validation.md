# M1.4 静态 IPv4 TCP DNAT 隔离验证

2026-12-25 · [M1.3 基线](m13-validation.md) `0ea5a3a` · [复验步骤](../tests/m14/README.md) · [验收范围](../ROADMAP.md#m14-静态-ipv4-tcp-最小闭环)

## 0.3.4 · 停撤回执定向复验

全新本地 QEMU TCG 来宾，OPNsense 26.7 CE Nano amd64，外层容器无网络、无宿主目录挂载。两张虚拟网卡均限制外部连接，保留默认 WAN 设备 vtnet1，在该设备配置实验地址 10.40.0.2。使用官方 stable/26.7 的 Mk 与 Templates。来宾 make check、make package、pkg add、pkg check -s 通过，导出包与来宾 SHA-256 均为 `9348fb5f784e9a54f750ae9eeeede8c79632cef7a77c8b1d71c24acf450b05f6`，包内 25 个 src 文件与工作树一致。

在新库中按[复验步骤](../tests/m14/README.md#复审故障)授权两对端口，运行 `ENAT_DISPOSABLE_LAB=1 php tests/m14/confirm.php`。直接检查插件服务当次 apply 回执，再独立核对落盘记录与 PF。三次场景均返回 Accepted、逻辑版本和原成功提交记录。

| 最终提交后连续读取失败 | 回执中 RecoveryBlocked | 回执中 WithdrawalVerified | 状态与实际规则 |
| --- | --- | --- | --- |
| 1 次 | 无 | 无 | 复核成功，Active、Match |
| 2 次 | 有 | 有 | 停止已持久确认，Stopped、Missing，保留 Succeeded 和 appliedAt，无未决风险 |
| 3 次 | 无 | 有 | 当次已撤净但仍有未决风险，新实例随后补记 Stopped，核实 Missing |

加载失败后本批停止新增、下批独立项成功、批删验空均通过。撤回授权后 revision 30、容量 0、Anchor 验空。本轮仅覆盖来宾内服务、SQLite 和 PF，未重跑 HTTPS、端到端流量及其他历史场景。Controller 侧对照仍待完成。

## 0.3.3 · 定向复验

同一隔离来宾再次验空后构建安装，make check、make package、pkg add -f 和 pkg check -s 通过。包 SHA-256 为 `e42fb3128af729d9236152ba2163536b054bdf9df7c2d79d780e3161e3366a21`。本地导出包摘要相符，25 个 src 文件与包内内容一致。

- 重跑 confirm.php。连续三次成功提交后读取失败，已确认逻辑接纳的响应保留 Accepted、mappingVersion、MappingSaved、OpeningStarted、RevisionAdvanced 和 WithdrawalVerified，同时仍有未决风险。新实例补记停止，原成功记录保留。一次、两次失败和批内加载失败回归通过。
- pair、duplicate、bulk、denied 通过。来宾实际读到同标签 8443 先转 B 后转 A，另有独立 8444。停撤后两个目标均为 Verified，再次 observe 仍有 B，8444 仍 Match。双项删除并撤回授权后 revision 195、容量 0、Anchor 验空，未应用草稿摘要不变。
- 只读复核发现连续两次回读失败后已保存 Stopped 并核实撤净，但当次 apply 的 effects 缺少 RecoveryBlocked 和 WithdrawalVerified。已在 0.3.4 修正并复验。
- 以下记录逐版列出验证范围。0.3.3 没有重跑全部早期场景。控制器侧对照尚未完成，未进入 M2。

## 0.3.2 · 独立复审后定向复验

在下述同一隔离来宾验空并收回授权后重建包，执行 make check、make package、pkg add -f、pkg check -s。使用相同的全新结构 4。导出包与来宾 SHA-256 均为 `fb901218775a02cea019e0bf55c852c6e40b0ea719421185892494e139e5e510`，25 个 src 文件与包内文件逐一比对一致。来宾 SQLite、接口及 PF 回归脚本通过。

- confirm.php 对最终成功提交后连续 1、2、3 次读取失败分别注入。一次失败核实保留，后两种撤净并保留成功时间。第三种先独立读取真实 PF 确认撤净，再由新服务实例经锁文件禁开标记补记 Stopped。未模拟整个文件系统失效或跨重启保留易失标记。首次加载失败当批停止后续新增，已核清时当次 risks 为空，下批独立项成功。
- 重跑 cycle、lost 和 denied。ACL、旧请求拒绝、空接口 InvalidEntry、创建和删除、8443 到 A 以及五项负向新连接通过。草稿摘要不变，主规则未出现草稿。撤回授权后 revision 158、容量 0、Anchor 验空。
- lost 验证原请求参数、两类版本存在且在旧请求前后不变。pair 验证两条映射后仅保留第一对规则，来宾直接调用 mountable 返回 true。此项未执行全局 Apply。
- mixed 在错误目标 B 与一条额外不可归类的阻断规则同时存在时，核实 A 声明 Stopped、B 偏差 Pending、另一条 Match。此时拒绝覆盖未知对象，错误入口仍可能开放，须管理员隔离处置。纯删除返回 Unknown 并保留 RecoveryBlocked 和 RevisionAdvanced。实验管理员仅移除额外阻断规则后，双项删除完成并验空。

## 0.3.1 · 统一契约静态子集

插件文档基线 `aa67b2e`，共用请求取 Controller `42d4ef6` 的 `contracts/gateway/v1/examples`，仅将 expectedRevision 换成来宾当前值。全新 OPNsense 26.7 CE Nano amd64、QEMU TCG，外层容器无外网，管理转发限回环，来宾证书与串口指纹一致。使用独立 TAP 与后端网络命名空间。官方 stable/26.7 的 Mk、Templates 构建，来宾 make check、make package、pkg add、pkg check -s 通过。导出包与来宾 SHA-256 一致，为 `3132e119b423438ad16b9997495cc4de84f110b48434d80c4d1ebea22450b418`。使用全新 SQLite 结构 4，不提供迁移。来宾跑过 tests/m12/sqlite.php、tests/m13/interfaces.php 和 pf.php。

| 场景 | 0.3.1 观察 |
| --- | --- |
| HTTPS、R08 | Read 和 Settings 的有效 apply 均 403，Settings 不能 observe。未授权的 check、apply 均 LocalDenied。旧 entry 请求、重复键、交叉 ID 拒绝。越界、UDP、未授权 VIP 分别返回 InvalidEntry、UnsupportedProfile、LocalDenied。枚举只见获准的私网地址，查询 lan 返回 403 |
| 创建删除、R09 | 8443 到 A，8444 未开放时、拒绝源、VIP 直连被挡，删除后新连接被挡。丢弃创建响应，旧版本重放 409，前后比较 revision、baseRevision、逻辑及入口版本、参数和提交时间均不变。删除不存在 ID 后旧创建 409 |
| R01、R05、R07 | 来宾 CLI 夹具在 SQLite 成功提交后的独立读取处注入故障。一次失败保留 Match，两次失败核实 Missing、Stopped 且成功历史保留。拦截第一次实际加载调用后保留已接纳项，后续新增 ExecutionBlocked。下批独立项 Match，前项 Failed、Missing，无未决风险 |
| R02、R04 | 同端口有效竞争均拒绝，越界项不影响有效项，已有占用保持。双项批删验空。在来宾 XML 留下未应用的 10.40.0.99 拒绝草稿后重复批删、创建和单删，XML 摘要不变，主规则未出现草稿。单删分别验证保留另一运行项、缺失项不补开及 WAN 分配待定时另一运行项继续到达 A2 |
| R03 | 实验室直接切换逻辑 WAN 的 XML 绑定，vtnet0 → epair0a → vtnet0。待分配时两项均 Unknown。改绑后先读到 Paused、Missing 并验空，地址就绪后独立重新取锁加载。PF 设备与新绑定一致。m-b 逻辑版本 83，实际版本 83 → 90 → 94。未对 epair 做端到端流量或原生 GUI 改绑验证 |
| R06 | 限定 Anchor 将 8443 目标和放行改到 B。observe 将原映射停撤，保留 A 声明与 B 偏差 Verified。8443 新连接失败，8444 继续到达 A2 |
| 父进程中断 | 确认 pfctl 描述符 3 持锁后杀掉夹具父进程，删除返回 503。释放 FIFO 后读到迟到 rdr 和 pass，observe 核清为 Failed、Missing，显式删除后新连接不通 |

只验证插件侧静态实验。observe 或 apply 发现已改绑后，在响应快照完成后单独取锁复核。无请求时的事件监听、定期巡检、完整异常恢复与自主重试均未验证。未对接 Controller 程序或 Kubernetes，未验证完整兼容、仅清理兼容或生产适用性。未接触真实网关、Incus。

## 0.3.0 历史结果范围

0.3.0 实验包在本机新建的 OPNsense 26.7 CE Nano amd64 来宾上跑通受限 HTTPS 创建、查询、实际 PF 核实和删除。三组旧预览样例按当时设备版本、时间及规则标签替换示例值。覆盖插件侧的静态路径。未运行 Controller 替身、Kubernetes、真实网关或 Incus。仍须由 Controller 独立核对场景结论及传输契约。

- QEMU TCG，PHP 8.5.8，SQLite 3.53.3。外层容器无外网，WAN 和后端经独立 TAP 与网络命名空间连接。受限管理网仅映射到外层回环，临时证书按串口指纹核对。临时凭据保存在易失目录。
- 来宾执行 `make check`、`make package`、`pkg add -f` 和 `pkg check -s os-external-nat`。全新来宾先安装同版开发构建，再覆盖安装收紧本地权限的最终构建。最终包 SHA-256 为 `d165652c1e5b8fc6ee244a1fe6507bce732d5b5dbe228d53241408c0c9983ed0`。导出后与来宾摘要一致，包内 25 个 src 文件与工作树一致。测试脚本未打包。
- 外层 PHP 重跑 M1.2 SQLite、GET 及 M1.3 路由、接口、PF 夹具。来宾直接连接 A 的 443、444 和 B 的 443，分别收到 A、A2、B，确认服务和回程可用。所有外部探测重新建立 TCP 连接。

## 权限与交接

控制台显式初始化、启用挂载、授权 WAN 读取。管理员协调一次防火墙重载后验空。仅授权 wan 上的 10.40.0.2 到 10.50.0.10，两对端口为 8443 到 443 和 8444 到 444。无授权时容量为零。有声明时不能替换授权，必须先删净。

| 对照 | 实测 |
| --- | --- |
| 有效 Create 请求 | 仅 Read 和仅 Settings 均为 403。Read 与 Write 同时具备的账户通过，能力查询回报对应权限 |
| 分权 | Settings 不能 observe。读写账户访问 Settings、原生 firewall/filter/get_rule 和 core/service/search 均为 403 |
| 本地动作 | 新增的 check、observe、apply 限 wheel，nobody 和 wwwonly 直接调用 apply 均被 configd 拒绝。此镜像管理端 PHP 进程以 root 运行。旧的只读 snapshot 和 interfaces 权限未变 |
| 整批解析 | 重复键、转义后重复、空对象替代数组、第二项用数组替代 entry、交叉 ID 均为 400。交叉 ID 报 DuplicateId。版本不变且声明和 Anchor 仍为空 |
| 独立授权 | GlobalUnicast 请求私网地址被拒为 AddressDenied。未经授权的 B 被拒为 LocalDenied。仅显式 AllowPrivate 且通过本地授权的入口可以创建 |

MVC 和后端分别校验原始 JSON。每次调用由 Web 创建 root 私有目录及一次性 Unix 套接字，configd 只传固定动作和随机引用，连接后立即解除路径。结果经同一通道返回，缺失或不完整时作为未确认处理。测试结束时未发现该类临时目录。进程异常死亡可能留下无监听者的空路径，没有可重放的请求文件。

## 三组样例与数据面

| 场景 | 设备证据 |
| --- | --- |
| [创建删除](../contracts/v1/examples/create-delete.json) | check 为 Allow。先保存 Pending，加载专用 Anchor，PF 两次稳定读回，再保存 Committed。observe 对应 Succeeded 和 Match，Rdr 的 tag 与 quick Pass 的 tagged、label 一致，地址策略未入声明。相同请求为 Unchanged，版本和提交时间不变。同 ID 改指 B 为 IdMismatch。删除后声明、两类规则和风险为空 |
| [本地拒绝](../contracts/v1/examples/local-denial.json) | 清空声明并收回本地授权，check 为 Deny，直接提交为 Rejected，原因均为 LocalDenied。没有版本推进、Pending 或运行规则 |
| [提交后丢响应](../contracts/v1/examples/lost-response.json) | 客户端主动丢弃返回体，重查核对 baseRevision、entryVersion、提交时刻、运行规则及风险。原批次作为设备侧对照返回 409 RevisionConflict。另以从未抵达的创建请求模拟查无 ID，显式删除推进版本，迟到创建同样返回 409 |

WAN 10.40.0.1 连接 10.40.0.2:8443 返回 A。仅开放这条映射时，8444、VIP A/B 的 443 直连，以及管理员明确拒绝的 10.40.0.3 到 8443 均失败。删除后 8443 不再通。已有连接的 PF state 未清理，也未以既有连接判断新流量。

并存两条时，删除 8443 保持 8444 的提交记录和规则不变，新连接仍返回 A2。第二次从专用 Anchor 人工移走 8444 的整对规则，观察为 Missing，再删 8443，两端口都不通，未补开 8444，最后显式移除其声明。

管理员控制台通过原生 Filter 模型另存一条拒绝 10.40.0.99 的规则，暂不 Apply。增量操作前后配置摘要一致，主规则未出现该来源。最后单独由管理员重载，来源拒绝才出现，两条已提交规则仍可读回并通过独立删除测试。该对照模拟其他管理员的未应用配置，未使用第二个浏览器会话。

## 一次真实加载中断

[来宾夹具](../tests/m14/interrupt.php)只替换实际加载的标准输入为受控 FIFO。生产路径先确认 Pending，完成语法预检，然后启动真实 pfctl。独立连接读到 Pending，版本为 33。procstat 显示子进程的描述符 0 指向 FIFO，3 指向操作锁。

1. 终止 PHP 父进程，确认 pfctl 的父进程已变为 PID 1。此时以版本 33 从 HTTPS 请求删除，收到 503，未确认 Deleted。
2. 允许旧进程完成。直接用 pfctl 确认迟到的 rdr 和 pass 已出现。它们未获最终提交。
3. observe 重新取锁，撤销未确认开放并读回 Missing。原声明仍为 Pending，提交结论 Unknown，保留 PendingOperation。显式删除后重查为空，8443 新连接失败。
4. 最终对照结束再次验空，撤回实验授权，容量归零，版本 46。

本次验证依赖下一次 observe 或删除触发核清。旧进程退出到下一次核清之间存在未确认开放窗口。尚无无人访问时的自治巡检保证。

## 保留边界

- 只实现私网静态 Exact IPv4 TCP、一个 WAN 和一个 VIP、至多八对唯一端口，单批最多八项、16 KiB。仅有 Create 和显式删除，不支持 metadata、Retry、Restore 或 resume。
- apiVersions、cleanupVersions、profiles 和 addressFacts 仍为空。完整保护、全范围冲突覆盖与变化标记未实现。实验脚本直接调用静态子集，正式客户端不能据此启用写入或确认网关整体清理。
- 无法归属的规则、半对规则、异常挂载或不稳定读回阻止确认。仍须管理员独占预留专用范围。后续阶段处理持续保护、失败持久化、缺失修复、异常恢复和动态能力。未验证断电、并行全局重载或其他补丁版本。
