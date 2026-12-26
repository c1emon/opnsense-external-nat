# M3 设备预验证与联调交接

起点 main 828ac4f。仅操作可销毁的 26.7 CE Nano amd64，SQLite v7，v1-d2，IPv4/TCP/DNAT/Static 单入口。采用 [M2](../tests/m2/README.md) 最终包摘要，拒绝同版本候选。若证实运行缺陷，另升版本，按 [资格规则](api.md#p4-兼容资格)复验。这里不扩展 P5–P8。

## 证据与阶段门槛

| 阶段 | 已有证据和缺口 | 本轮判据 |
| --- | --- | --- |
| 1 审查 | [P3](p3-validation.md) 旧包有正常恢复、回退禁开、失败退避、半对规则和中断。[P4.6](p4-validation.md#p46-隔离复验) 最终包只冷启空库。M2 已有真实流量和单网关竞争 | 分离新连接、PF、SQLite、API 四层证据，历史结论限定原构建 |
| 2 本地 | early 清提示并恢复存储，start 执行 recover 后排队 inspect。StateStore 非阻塞互斥，失败不能推定已清理 | 重跑 journal、interleaving、confirmation、retry、unit41–46。模拟丢响应和迟到写，重建服务核实版本、未决限制和事件。不得按超时重放 |
| 3 隔离设备 | 旧版 boot33、guard35 无法证明当前包带状态启动 | 正常重启分别带有效声明、停止及事件、Pending、Deleting。首次读取直接查库和 PF。核对原声明及版本，未核清不得重开，撤销不得复活，停止和事件独立保留。采样须说明盲区 |
| 4 自主与保护 | M2 未覆盖设备离线维护。lab44/45/46 已验 HTTPS ACL、显式 Restore、过期 Resume、授权损坏、退役 | 无 Controller 下断链、失址、恢复、缺规则，区分定时和触发。错指 B、孤立 pass 必须停整项并撤空，保留 A 声明占用和 B 偏差及撤销证据。撤权后重新授权不能解除停止。删除最后声明后按事件解除，旧请求不得改写。管理员专属停用、退役、孤儿清理沿用 ACL 及本地反例 |
| 5 复审 | 单侧不能证明端点交接 | 独立审查、修正、复审，记录未覆盖项，验空并销毁 |

## 联调接口

V1Controller 的 status 快照失败、MappingAction 的 observe 通道异常均可返回 503 EvidenceIncomplete。只读观察按 M2 有界退避，记录路由、状态、版本及完整性。Controller probe.go 在同版读取后检查两份保护、覆盖、Ready 及 Gateway 风险，任一不满足可报 ProtectionUnknown。分别留证，不从历史瞬态反推唯一原因。

沿用 [M2 网络](../tests/m2/README.md#m21-可重复环境)。双网关仅规划两个无外联网络命名空间，各自拥有独立磁盘、串口、证书、身份、受限管理转发和 WAN 探针。后续显式接入同一隔离后端段，用独立回程路由区分 WAN，避免两个独立同 IP 后端冒充共享 VIP。管理端仅能访问两台指定 HTTPS，禁止 WAN 互通。暂不创建第二台。

[Controller 路线图](../../external-nat-controller/ROADMAP.md#m3让中断和恢复可验证) 已记录 C4/C5 本地验证。联合阶段另验旧主隔离、真实切主与迟到请求、平台撤权、冻结、Secret 消失后按 UID 接续、VIPReservation、同名重建、共享与跨网关责任、模式切换和退役确认。最后一份责任核清前持续保留端点。插件 revision 无法隔离仍持有效权限的旧主。

## 本地与来宾准备记录

- 2026-12-26，断网 Ubuntu 24.04 容器 PHP 8.3、真实临时 SQLite，37 次回归通过。新增 [reconnect](../tests/local/reconnect.php) 在内存设备上组合端口违规与错误目标，模拟撤销加载失败，重建服务核清。Create、Resume 忽略返回后重读，最后声明删除后事件仍在。旧版本写入拒绝。未模拟传输层或旧主隔离。
- [设备脚本及步骤](../tests/m3/README.md)。使用本地 Ubuntu 工具容器，手工安装与 Dockerfile 相同的工具，断网实例由 docker cp 构造只读介质。首次 TCG CPU max 在插件安装前出现 ZFS AVX2 panic，销毁后以 qemu64 从原始镜像启动。管理证书按串口校验 TLS。首次静态 WAN 通过串口执行 wan.php 等价配置，随后用 prepare 安装验包、启用并核实 Full、Ready，revision 1 验空，授权到 2。脚本增量通过更换只读介质带入，未更换插件。
- 有效映射在 revision 5 正常重启，early、start 可见，首次直接比较整条记录和 PF 通过。重建 VNET 前即已恢复原规则对，前后 8443 到 A，8444 及直连 VIP 不通。业务探测限于新连接。

## 带责任启动

均在同一独立磁盘上执行，除注明外使用 shutdown -r now。重启期间没有 Controller 请求，后端 jail 在首次核查后才重建。

| 路径 | 设备观察与结论 |
| --- | --- |
| 首轮 Pending | 注入 revision 6，撤空后重启。首次检查已到 10，映射版本 3 未变、实际版本由 3 到 8，A 可达。未捕获中间退避，不能确定关机前巡检是否抢先核清 |
| Stopped 和独立事件 | 修改端口到 9443，异步巡检停止并撤空，revision 12。正常关机后的引导停在内核磁盘挂载附近，读写计数不变，QEMU reset 后同盘启动并执行两个插件钩子。首次比对原记录及事件未变、实际为空，重建后端后仍拒绝连接。此轮包含额外复位。最后声明删除到 15，原事件仍可查询，指定 Resume 忽略返回后重读确认清除到 16，旧版本拒绝、当前版本重复 ID 拒绝 |
| Pending 复测 | 额外只读钩子在 early 之后采到 revision 20、Pending，start 之后 21、Failed、failures 1，两点 PF 各零行。首次直接复核未开放，原生 PF 为空，WAN 拒绝。07:56:00 UTC 状态仍在退避，到期 07:56:02，该时刻巡检后到 24。同一声明新实际版本成功，退避清零、WAN 到 A。未手工通知或重放写入 |
| Deleting | early 采到 25、Deleting，start 到 27、原记录消失。两次均零规则，登录后直接验空、独立串口验空，重建后端仍无新连接 |

故障状态通过持锁写实验库注入，不是运行代码制造的自然故障。采样只能说明观察时点，不能证明整个启动期间无瞬时开放。无后端时仅凭 WAN 不通也不能证明 PF 为空。

## 并发读取

- 在 27 验空后，用只具 Read 的临时账户通过原生回环 HTTPS 跑 [contention](../tests/m3/contention.php)。正常 status、observe 为 200。持有同一 StateStore 独占锁期间，两个独立 configd 请求分别返回 503、revision null、EvidenceIncomplete。释放后均恢复 200，整库逻辑状态不变，退出后独立确认用户已回收。未改锁策略，未增加写重试。
- 状态快照和 observe 的后端操作会竞争同一个非阻塞锁。另有超时、通道异常等路径。此实验确认一种充分原因，未证明 M2 的每次 503 都由锁竞争引起。
- [unit45](../tests/p4/unit45.php) 另用设备替身复核绑定读取短暂失败，得到 runtime 覆盖不完整、health Unknown、提示失效，下次完整观察恢复 Ready。Controller 同版探测会将这种证据判为 ProtectionUnknown。该判定不等于 HTTP 503，也不代表零占用。未复现 M2 首次探测的精确时序。联调要记录每次状态与观察版本、health、覆盖、保护和风险范围，保持责任，证据不足时禁止写入与释放。

## 失联维护与偏差

无 Controller 参与。使用外层 WAN 新 TCP 连接、独立串口 PF、直接读库与本地 v1 状态交叉核查。

| 故障 | 注入及结果 |
| --- | --- |
| 缺少 pass | 30 仅剩 rdr，8443 不通。未触发 inspect，跨分钟后同版同标签规则对恢复，读到 A |
| 目标 A 被改至 B | 在 30 替换专用 Anchor，串口确认两条规则到 B，8443 实读 B。通知 configctl inspect 后到 32，TargetMismatch、Stopped、原 A 及版本 28 不变，逻辑占用 1、实际用量 0。偏差明确 B:443 和原外部入口，withdrawal Verified，风险空、覆盖完整，无独立事件。PF 验空、WAN 关闭。未核清时的风险通过本地失败注入另验 |
| 本地撤权 | 显式 Restore 到 35，撤权到 37，恢复授权和巡检到 38 仍为 LocalDenied、Stopped。首次再次 Restore 串口报诊断，未保留原因。重读 38 确认未提交及 PF 空后再发起，41 生效。未据此判定是锁冲突 |
| 失址、断链 | 移除 WAN 地址后通知巡检，43 Paused、PF 空，恢复到 46 且到 A。QEMU set_link w off 后确认 no carrier，48 Paused、PF 空。on 后 51 且到 A。使用显式异步通知，不推断仅靠物理链路事件的时延 |
| 孤立 pass | 51 刷除专用 rdr，串口仅见原 pass。通知巡检到 53，Stopped、Anchor 空。删除后 56 验空 |

0.6.7 的授权损坏、紧急停用、退役及维护权限继续采用 P4.6 原生结果和本轮本地 unit42–46。指定孤儿的身份、旧版本、前置保护和失败拒绝见 unit43。没有扩展现场权限或重做旧库回灌。

在 56 验空后复用 P3 lab35，外层测试进程持 worker 共享锁排除分钟任务干扰。实际 pfctl 加载后、Succeeded 仍需确认、确认已解除三个点依次中断执行子进程，分别核实 Failed 首次退避、Stopped 保留成功史、Active 原记录继续运行。三轮均通过，脚本清除实验授权。77 验空，声明、风险、事件为空，覆盖完整，专用 Anchor 空，WAN 关闭，pkg check -s 通过。
