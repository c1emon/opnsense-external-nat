# P8A.1 任务 01 · 设备端映射调用链

依据本仓库 `743affc` 的 PHP 源码。以下次数是指定路径的静态推导，实际计时见[设备记录](p8a1-device.md)。查询以映射视图为主。

## 请求、锁与回包

1. [V1Controller] 的 POST apply 先检查写权限。apply、GET observe 和 POST check 经 [MappingAction] 校验方法、请求体和结构，再由 [MappingChannel] 建立临时 Unix socket，通过 [configd 动作] 启动 [mapping.php]。脚本回连、读取请求，[MappingService] 的 `dispatch` 再解析。通道等待连接 6 秒，响应流超时 45 秒，两者都不能用作执行耗时。通道失败返回 HTTP 503 / EvidenceIncomplete，写入结果仍需查证。
2. 每次 `execute` 进入 [StateStore] 的 `firewallLocked`，先取 [FilterLock] 的 `/tmp/rules.debug` 共享锁，再取插件状态独占锁，均非阻塞。读请求也竞争独占锁。整个批次共用两把锁，覆盖状态读取、恢复、接口与 PF 采样、规划、数据库事务、加载和验证。[MappingOperation] 先读 `operationState`，除 check 和控制台 mappings 外先做 `MappingRecovery::handoff`，再比对请求携带的 expectedRevision。冲突返回 409，不能假设此前未执行恢复。
3. 先释放状态锁，再释放 filter 锁。若扩展让出执行机会，在锁外提示巡检。脚本写回并关闭 socket 后，apply 或 observe 才按 `needsRebind` 决定是否重新取锁、重读并重算。此时 HTTP 客户端未必已收到响应。后续异常记日志，不改已写回的结果。

## 创建、更新和删除

[MappingBatch] 的 `apply` 保存批前版本，识别新建和可恢复项，先删除，再批量规划，最后逐项执行 upsert。批次中可有多次提交，需看逐项结果和 risks。

- **创建**。有新建、可恢复项或删除时先走 [MappingWithdrawal]。新建和恢复经 `IncidentRecorder::inspectAndContain → OperationFacts::allocation → StaticAllocation::plan`，进入 `admit` 后再查 PF、接口、本机地址、共享冲突和准入条件。Static / Direct 可立即开通时复算计划，走下述开通流程。容量等原因需要等待时仅保存声明。已有同 ID 先核网络身份，重复 Create 可返回 Unchanged，元数据不符则拒绝。Restore 仅对满足条件的 Stopped 声明重新准入。
- **更新**。`existing` 对不存在和网络字段变化分别拒绝为 NotFound、IdMismatch。Update 省略或重复元数据为 Unchanged，有变化才替换或清空并 `saveDeclaration`。单纯更新不触发批内分配或开通，仍有公共恢复路径。混合批次须单列。
- **删除**。标记 Deleting，非 Dynamic 父行置 withdraw，先 `saveDeclaration(cleanupOnly: true)` 阻断恢复。即使 ID 不存在，非空删除列表也经过保存和撤回检查。`withdraw` 采样 PF、绑定和地址，限制 Dynamic 子项，`selectRetained → shrink` 只保留可证实项。需要替换时加载保留集并回读，新增管理员冲突只会继续缩小集合。经 `settle` 后 `DynamicRows::remove` 删除声明及相关行，有原记录时再保存。异常阻断批次，返回 Unknown / PendingOperation，按 effects 区分已登记、已验证撤回和已移除。

### 开通与持久化

[MappingOpening] 的 `open` 正常成功时按以下顺序处理。

1. 保存 Pending，重新检查漂移和授权，对现有 live 集合加本次端点，交给 [StaticAnchor] 渲染整个子锚。依次执行 `pfctl -a external-nat -nf -` 和 `-f -`，子进程继承两把锁。加载后 `verifyLoaded + assertOpen`。
2. 保存 Succeeded、confirming=true，执行 `confirm`。清除 confirming 并持久化，再次 `confirm`。这条路径内有 **3 次保存、3 次加载后 PF 验证**，尚未计入前置采样和后续重算。若验证失败，按执行和提交阶段停止扩展、重读或撤回，必要时记录停止标记。Accepted 可伴随 VerifyFailed。

每次 `saveMappings` 以 SQLite `BEGIN IMMEDIATE` 重验版本和原记录，推进 revision，折叠 Dynamic 行，由 [MappingStorage] 写入 declarations 和 attempts（基线清空重写，[P8A.2](p8a2.md) 起按变化写入），COMMIT 后重新读取并核对。`saveDeclaration` 遇提交结果不明会独立重读。撤销登记无法确认时仍尝试在原锁内收缩，不能据计划宣告成功。

**Dynamic 分歧**。Dynamic Create / Restore 在批前调用 [OperationFacts] 的 `sampleInterface`。准入时 [DynamicFollow] 的 `select` 评估地址，保存父声明即可返回 Accepted。实际子端点在后续 `rebind` 中依稳定性、绑定和容量竞争，`attempt → MappingOpening::open`。已观察到的地址丢失可触发限制和撤回，旧采样不能授权新开通。应分别计量声明回包与子端点确认。

## 查询和巡检

capabilities 与 status 使用 [Snapshot] 的 `local` 读取状态时只取插件独占锁。[InterfaceQuery] 的 `snapshot` 使用双锁，读取接口并更新观察提示。下文的设备控制台查询与 Gateway API 的 observe 要分别计量。

[Snapshot]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/Snapshot.php
[InterfaceQuery]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/InterfaceQuery.php

- **observe**。[RuntimeObservation] 的 `observe → withdraw → report(enforce: true)` 会处置风险。报告重新采样 PF，可记录事件、收缩并再读，最后 `MappingView::project` 生成 mappings、coverage、risks 和保护信息。证据不足时看 coverage 和空 changeToken，不能按空规则处理。恢复交接失败可退回 snapshot。回包后仅在无 Dynamic 父声明时允许 `rebindAfterObserve` 处理静态项。
- **其他读入口**。[admin.php] 的 mappings 走 `execute → snapshot → report(enforce: false)`，不走上述主动处置。check 走 `MappingBatch::check`，按策略、能力、本机地址判断候选，不验证实际 PF 开通。
- **巡检**。[插件回调] 中 cron、防火墙生成和 newwanip 触发 inspect。[inspect.php] 先置 pending，独占 worker 锁合并提示，每次最多两轮。[InspectionWorker] 等待 filter 空闲，消费提示，单独执行 `recoverStorage`。未注册且无记录、无停用或退役等状态时仅加锁轮询地址。其余走 `inspectCycle → execute(inspect)`，重新取双锁轮询接口，[Reconciliation] 的 `inspect → recover` 撤回并清理 Deleting，再由 `RuntimeObservation::inspect` 检查覆盖和风险。
- **重算**。满足条件时另一次 `execute(rebind)` 重新采样、先撤回，按需修复缺失规则，再规划并逐项复核开通。扩展预算从首次 `deferExpansion` 检查起算 3 秒，仅在完整尝试之间让出，不能作为持锁上限。重算成功也不覆盖原巡检证据不足。worker 异常尝试恢复 pending，留待重试。

## 测量点与保留边界

| 分段 | 建议记录 |
| --- | --- |
| 请求和并发 | 客户端总时长、configd 回连、脚本回包、回包后工作分别计时。每次取锁记录成功或冲突及持有时间，另计 worker 等待和合并轮次。 |
| 状态和规划 | 按批大小、声明数、端点数、Dynamic 子项数分组，统计读取、规划及复算次数、每次事务和提交后核对时间。 |
| 设备 I/O | 分开计接口轮询、普通观察、本机地址、PF 采样、渲染、预检、加载、验证及异常收缩。一次完整 [PfObservation] 双读调用两次 [RuntimeReader] 的 pf，每轮状态加五组规则查询，正常共 12 次 pfctl。失败或追加验证另计。 |
| 最终结果 | 分开统计正常、等待、拒绝、未确认和随后恢复。记录巡检提示至完成、声明至可观察确认的间隔，避免把回包耗时当成收敛耗时。 |

保留双锁顺序、版本与所有权校验、先撤回后扩展、提交确认和 PF 稳定双读。两次读不一致只能保留共同的正向证据，缺失父挂点时的清理读不能证明开通。各段实际耗时、竞争概率、规模拐点和真实流量可达性均未知，不能从调用次数认定瓶颈。

[V1Controller]: ../net/external-nat/src/opnsense/mvc/app/controllers/Clemon/ExternalNat/Api/V1Controller.php
[configd 动作]: ../net/external-nat/src/opnsense/service/conf/actions.d/actions_external-nat.conf
[插件回调]: ../net/external-nat/src/etc/inc/plugins.inc.d/external_nat.inc
[mapping.php]: ../net/external-nat/src/opnsense/scripts/external-nat/mapping.php
[admin.php]: ../net/external-nat/src/opnsense/scripts/external-nat/admin.php
[inspect.php]: ../net/external-nat/src/opnsense/scripts/external-nat/inspect.php
[MappingAction]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingAction.php
[MappingChannel]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingChannel.php
[MappingService]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingService.php
[StateStore]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/StateStore.php
[FilterLock]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/FilterLock.php
[MappingOperation]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingOperation.php
[MappingBatch]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingBatch.php
[MappingWithdrawal]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingWithdrawal.php
[MappingOpening]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingOpening.php
[StaticAnchor]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/StaticAnchor.php
[MappingStorage]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingStorage.php
[OperationFacts]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/OperationFacts.php
[DynamicFollow]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/DynamicFollow.php
[RuntimeObservation]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/RuntimeObservation.php
[InspectionWorker]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/InspectionWorker.php
[Reconciliation]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/Reconciliation.php
[PfObservation]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/PfObservation.php
[RuntimeReader]: ../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/RuntimeReader.php
