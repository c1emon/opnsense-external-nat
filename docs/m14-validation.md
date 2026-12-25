# M1.4 静态 IPv4 TCP DNAT 隔离验证

2026-12-25 · [M1.3 基线](m13-validation.md) `0ea5a3a` · [复验步骤](../tests/m14/README.md) · [验收范围](../ROADMAP.md#m14-静态-ipv4-tcp-最小闭环)

## 结果范围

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
