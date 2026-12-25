# P3 自主运行和异常恢复验证

2026-12-25。静态 IPv4 TCP DNAT 实验包 **0.5.5**，仅新建 SQLite v6，Gateway API v1-d2（线上 v1）。保持 Unsupported 和 protection.complete=false。没有 M2、M3、正式 Controller 联写、真实网关或 Incus 实验。未重跑 M1。

## 证据范围

| 阶段 | 证据 |
| --- | --- |
| [P3.1](p31-validation.md) | 真实热回滚日志、early 挂载顺序、提交限制、严重事件、回退信号边界 |
| [P3.2](p32-validation.md) | 真实分钟任务、无人访问失址与恢复、易失提示、重复提示和读取失败 |
| [P3.3](p33-validation.md) | 独立修复中间状态、部分缺失和孤立放行、降额、正常重启和全局重载 |
| [P3.4](p34-validation.md) | 来宾首档定时重试与真实 PF 成功，模拟时钟逐档及共享故障 |
| P3.5 | 0.5.5 集成回归及下述故障注入。前四阶段证据按实际实验包保留 |

本地使用无网络 Linux arm64 root 容器，来宾为本地 Colima 下 QEMU TCG 的 26.7 CE Nano amd64。运行容器无外部网络，网卡各自 restrict=on、没有宿主端口映射，来宾不挂载宿主目录。只读 ISO 传入源码和样例。在同一隔离来宾内先验空再更换同结构实验包。未测试旧预览库升级。

## 本地自动化

[复验步骤](../tests/p3/README.md)覆盖 1 个 P2.1、7 个 P2 unit 和 12 个 P3 脚本。使用真实 SQLite，设备边界和时间按用例替换。Controller 工作树 f002dc2，与 57be50b 的共同 API 文档及 contracts/gateway 无变化，样例树 4f128656e5be83e27b6382c78c5a1093a84a9d82。对照 autonomous-retry 和 separate-repair 的阶段、提交与运行读回，验证逻辑版本、实际版本、原成功时间和操作边界。混合请求使用 apply-versions 中的静态项，补测嵌套转义重复键与空 metadata。未执行含 Restore 的完整场景。incident-save-failure 的保存失败和孤立放行风险按当前支持范围用故障注入验证。

## 0.5.5 来宾集成

- 原生 make check、make package、pkg add -f、pkg check -s 通过。测试脚本不入包。
- lab35 在实际 PF 加载完成、成功与限制已提交、限制解除已提交三个位置暂停测试进程。父进程先核实内核中的规则，再终止该进程并执行核清。三种结果依次为 Failed 且开始首档退避、保留 Succeeded 并保守停止、保留原成功及实际规则。版本和已证实的成功时间未变。
- late 在真实 pfctl 等待输入时终止 PHP 父进程。操作锁仍阻止删除，迟到规则到达后核清 Pending 并撤净。lab25 与 lab26 复验只读状态、独立删除、最终提交后读取故障、删除结果不明、持续存储故障和重复目标偏差。上述脚本均退出 0。
- channel 经实际 configctl 调用安装的 apply 动作，使用 lost-response 请求并替换实验 revision，传完后立即断开本地客户端。configctl 退出 0，SQLite 和 PF 均已成功，原版本重发发生冲突。另以服务层混合请求核实合法删除不被另一项无效端口阻塞。没有冒充新一轮 HTTPS 或 ACL 验收。

## 配置回退和重载

在一次性来宾完成空库和身份检查后，实验管理员把当前 /conf/config.xml 另存至来宾内，并将相同内容置于原生最近备份位置。预设失败恢复，临时使来宾配置无法解析，再使用原生 Core Config 加载。原生恢复的文件与此前副本逐字节相同，审计中出现一条真实 /conf/backup 成功记录。该故障仅由实验管理员注入，插件没有写入 XML。

固定动作检测后 revision=258，health=Degraded，有回退事件。旧 revision、错误事件及提高额度全部拒绝。正常重启后原生最新日志中该记录为零，持久事件 ID 与版本保持相同。核实隔离、配置副本、包、接口与 PF 后执行本地 acknowledge-rollback，revision=259，事件清除，空 Anchor 未开放。此结果只证明本次原生审计格式下可识别成功恢复。早于日志、轮转已丢失、工厂回退及其他格式的限制见 [P3.1](p31-validation.md)。

随后在同一来宾接纳 DHCP 原址实验项。实验管理员向 pfctl 提交错误语法，确认退出 1，重新加载此前已核实的原生规则文件，读回原成功行与实际规则一致。这是管理员复现加载失败和旧规则回用，未修改系统加载器或证明所有并发时序。持有操作锁时 configctl 外层退出 0 而正文为 Error (1)，待处理提示保留；释放后下一次固定动作完成，历史及 PF 一致。手工移除专用子规则，确认 Anchor 为空后调用 IPv4 变化钩子，再次独立核实同版规则和原成功记录。没有将通知返回值当作生效证据。

## 跨重启禁开

guard35.php 在核实单个真实成功入口后，向实验库注入同版待核实限制，再主动撤空专用 PF。未保存 Stopped 就正常重启。启动过程实际执行 early 与 start。首次核对仅直接比较 SQLite 和 PF，原记录除阶段变为 Stopped、原因变为 RecoveryBlocked 外完全一致，Succeeded、两项版本及 appliedAt 均保留。实际 Anchor 为空。该场景与 lab35 的进程中断互补，不是物理断电测试。最后清理实验声明与授权，核实两项用量均为零、无待重试、空 Anchor、Unsupported 和保护不完整。

## 独立审查与修正

三名独立审查者分别核对安全边界、契约与集成正确性。修复撤销事务和独立读取均失败时的易失保护遗漏，新增二次采样发现偏差时的有界收缩，保持手工重试只接管原任务，未执行的项不计失败。PF 变化和读取异常使旧提示失效，存在不应运行的规则时拒绝解除回退。复审核对原问题，interleaving.php、containment.php 和 contracts.php 分别验证上述交错与样例。未增加新的 API 操作或兼容等级。

最终本地重跑 20 个脚本全部通过。额外核对同 ID 删除重建时旧提前重试失效、到期后与新申请统一排序竞争额度。插件及 P3 测试范围共 49 个 PHP、inc 与 syshook 文件通过 php -l。单项审查和整体复审均是独立静态检查，执行证据按上述环境区分。

## 实验包

宿主文件为 `net/external-nat/work/pkg/os-external-nat-0.5.5.pkg`，37,013 字节。宿主与来宾 SHA-256 均为 `f05ea57d5a3ceb4d7fe3c84100db9426acc88cbd1c9e5bffa58a4fdc79536613`。包内 33 个 src 文件与工作树逐字节相同。沿用仓库忽略规则，二进制不入 Git。未做正式签名、发布、升级或性能资格验证。
