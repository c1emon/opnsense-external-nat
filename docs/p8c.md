# P8C 单网关生命周期操作

适用 SQLite v11。命令由网关本机 root 执行，Controller 不具备本地管理权限。先阅读[构建资格](c7-compatibility.md)及 [P8B 批中快照记录](p8b-device.md)。

**升级前注意**　1.0.2 核实产品身份、amd64 架构和构建资格后可以报告 Full。未测试的平台版本仅提示。已有 SQLite v11 会保留授权、额度、声明和保护状态，启动或巡检可能按原授权恢复业务。不能把停止 Controller、换包或旧实验包的 Unsupported 当成设备停用。先核对旧库和在途责任，在维护窗口按[同格式升级](#同格式升级)执行。

**从 1.0.0 升级至 1.0.1**　升级后默认允许规范独立调用共存，无需改 SQLite 或重新注册。原先仅因第三方调用而阻塞的开放、恢复或动态跟随，可能在首次巡检时继续执行。升级前先核对现有授权和待恢复声明，协调其他插件的动态端口、VIP 及入口顺序。特别检查是否有其他转换转入 IPv6 Firewall 放行的目标。无法确认时先隔离受影响业务，避免依赖旧版的挂载偏差作为停用手段。

升级后在 Maintenance 验证挂载并单独核对业务。Independent calls 只统计主表可识别的独立 RDR 和过滤调用次数，不表示插件数、映射数或端口无冲突。撤销自有入口后，后续规则仍可能接收新连接。退役和 VIP 复用前另查第三方引流，保留原有 Claim 交接和本机卸载核验。

## 首次安装

仅适用于确认无历史部署和清理责任的新网关。若存储目录 `/usr/local/var/external-nat` 已存在、原有存储丢失或无法确定来源，隔离并按[历史恢复](#历史恢复)核查，不得重新初始化。以下以 1.0.2 为例，使用受信来源的同版 pkg 和 SHA256SUMS。先确认 FreeBSD ABI、产品架构和依赖，在设备本机核对摘要与清单中该文件对应的值，一致后才安装。

```sh
sha256 -q os-external-nat-1.0.2.pkg
tar -xOf os-external-nat-1.0.2.pkg +COMPACT_MANIFEST
```

确认清单中名称为 `os-external-nat`、版本为 `1.0.2`、ABI 与目标一致，`deps` 中的 PHP SQLite3 包与设备 PHP 版本匹配。缺少依赖时先按平台流程处理，禁止跳过依赖检查。

```sh
pkg add ./os-external-nat-1.0.2.pkg
pkg query '%v' os-external-nat
pkg check -s os-external-nat
```

1. 确认包版本和文件校验通过。管理员使用 Management View、Management Maintenance 和 Management Settings 权限打开 **Services → External NAT → Maintenance**。独立 SQLite 不包含在原生配置备份内。
2. 在 **New installation only** 确认全新部署，点击 **Initialize storage**。核实 revision 0、未注册、零额度和空授权。状态未知时先复查，禁止反复建库。
3. 点击 **Verify integration**。确认专用名称未被占用、无保护阻塞，再点 **Register anchors** 并重新核对。仅在明确挂载偏差时，由管理员确认维护窗口和其他待生效规则后使用 **Reload firewall**。这会重载全局防火墙。超时或忙时先复核，不能盲目重发。
4. 再次核对，要求 PF hooks 为 Verified，确认 rdr 和 filter 调用点、空锚及每分钟巡检正常。随后在 Settings 按需配置 WAN、允许规则、共享与双额度，预检、提交并回读。未授权前不开放入口。
5. 为 Controller 单独创建仅有 Gateway Read 和 Gateway Write 的 API 账号，按配对 Controller 仓库 `external-nat-controller/docs/operations.md` 的「接入验证」核实 HTTPS、实际能力、授权和转发路径。管理与紧急停用权限不得授给 Controller。

## 本机状态与故障判断

**1.0.2 的查询诊断。** 1.0.1 将多种失败合并为 `Cannot confirm External NAT settings`，单凭这条消息无法确定原因。以下分类适用于更新后的 CLI 和本地管理查询，Gateway v1 仍使用原错误合同。先核对命令、时间、退出码和设备日志。命令退出 1 且无 JSON 时，本次结果未知。

| 提示或日志类别 | 处置 |
| --- | --- |
| StateBusy、FilterBusy | 状态操作或过滤器操作仍在进行。短暂等待后重新查询。反复出现时核对同期巡检、Controller 请求和系统重载记录 |
| StorageBusy | SQLite 返回 BUSY。稍后重新核实，持续发生时检查并发数据库访问。不要删除锁文件或数据库日志 |
| StorageUnavailable、FilterUnavailable | 检查存储、文件权限或系统过滤器协调条件，不把无法取得锁当作空闲 |
| StateInvalid | 暂停变更，核实数据库、保护交接和备份。不要重新初始化，无法确认保护且存在暴露风险时先隔离 |
| EvidenceIncomplete | 核对缺失的运行或保护证据。先查实际规则与日志，不能单凭查询失败执行撤销或重发写入 |

若 `status` 或 `mappings` 提示 `Check device logs`，按执行时间查找 `External NAT CLI status unconfirmed (EvidenceIncomplete)` 或 `External NAT CLI mappings unconfirmed (EvidenceIncomplete)`。日志仅标明命令和错误分类，不包含原始异常。

**巡检诊断（草稿 `5249a0e` 之后的源码）。** worker 最终失败时，`inspection deferred` 或 `inspection unconfirmed` 后附失败轮次。例如 `round=2 stage=inspect reason=StateBusy lockSleeps=4` 表示第二轮在映射核验阶段失败，本轮累计因业务取锁竞争休眠 4 次。该计数不含过滤器空闲预检和轮间退避。若首轮也失败，同一条日志会保留首轮摘要。第二轮也可能由新通知触发。

先区分 `filter-idle`（等待系统过滤器空闲）、`storage`（存储恢复）、`discovery`（注册前采样）、`inspect`（核验）和 `rebind`（重算）。阶段不能识别持锁者。复查下一次成功巡检时间、映射及端点运行证据。若 Dynamic 连续采样间隔超过 90 秒，原端点仍可能为 Match，需等待重新采样确认稳定。停用仍待完成时优先核实保护和隔离。

配置回退交接标记结构无效时，`status` 提示 `Invalid External NAT state`，管理状态查询归类为 `StateInvalid`。若仅回退字段无效，巡检和手工重试仍可尝试撤销已在数据库登记的任务。Gateway `observe` 也可能触发设备处理已有撤销，调用者不能指定撤销对象。即使返回 503 且独立回读的数据库 revision 未变，PF 规则也可能已经移除。紧急停用仍尝试移除可安全撤销的规则。异常标记和待核实的撤销记录会保留。须核实隔离、实际规则和持久状态，不要手动清空锁文件。

设备重启或 Dynamic 换址后，网关可以处于 Ready，而映射仍报告 `Stabilizing` 且没有可用端点。按映射核对地址、端点数量、运行证据和新连接。不要仅凭网关健康或 Controller 上次报告的版本判断业务已经恢复。

status 不实时核实 PF，退出 0 仍须检查 health 与 protection。mappings 采集实际运行证据，可能持久登记动态失址并通知巡检。退出 3 时查看 JSON 的 risks、coverage 和 protection。普通页面刷新读取已保存证据，刷新失败后页面旧值只供追溯。

本机 `admin.php status` 输出 JSON。若产品元数据不可读且存储仍可核实，控制台会保留 revision、rollbackId、保护与重试信息，版本和 compatibility 为 null，profiles 为空，changeToken 为 null，并在标准错误提示后退出 1。脚本须检查退出码。此时只能使用独立核实的诊断信息，禁止凭部分结果恢复业务。修复元数据后重新核实资格。Gateway API 的元数据校验维持原要求。

未注册调用点的空库若有原生配置回退事件，应先按[配置自动回退](design.md#配置自动回退)隔离核查。执行本机 `acknowledge-rollback` 时，还须确认 PF 正在运行，连续两次检查均证明专用名称与两类调用点完全缺席。证据不足时保留回退保护。确认回退不解除紧急停用。

## 备份及校验

```sh
admin=/usr/local/opnsense/scripts/external-nat/admin.php
umask 077
base=/usr/local/var/enat-backups
mkdir -m 700 "$base"
php "$admin" backup "$base/pre-upgrade"
php "$admin" verify-backup "$base/pre-upgrade"
```

首次建立独立私有父目录。后续使用不同的空闲名称。仅用可信、绝对、无软链接路径，父目录须 root 拥有且权限 0700。成功目录内只有 root 0600 的 state.sqlite。严禁导入不可信文件，完整性检查不能证明来源。按敏感配置保护副本，另行离机保存。原生配置、管理员权限、证书与 Controller 的状态须分别管理。

- backup 取得操作锁后读取完整 SQLite，拒绝正在执行的批次、未决本地保护标记或停用请求。复制后重新校验。备份期间可能短暂争锁，避开密集写入。不能仅凭新目录存在判断成功。
- verify-backup 只读核对权限、独立文件、回滚日志格式、完整性、表结构、外键、授权、保护状态和声明格式。热日志、WAL、损坏库、其他版本均拒绝。不要自行删日志文件。备份可能含 Pending、Deleting、部分已完成的业务，检查通过只说明库可读。
- 所有步骤须确认退出码为 0 和预期回执。失败保留目录和现场，复核当前状态后换新目录。原生配置备份不包含本独立数据库。

## 同格式升级

**1.0.1 → 1.0.2 升级。** [隔离网关验收](m5a.md#102-草稿定向验收)使用已核验的 `os-external-nat-1.0.2.pkg`，保留 SQLite v11、Gateway API v1 和现有 Anchor 登记。下方换包命令仅适用于从 1.0.1 升级。不要把新版本的 Full 判定当作升级完成的证据。

验收时按以下三步核对升级前后状态。重点复查 Controller 调谐、巡检和过滤器重载期间的查询结果，确认写入和紧急停用未进入查询等待，未完成撤销可继续处理。另查独立 Anchor 共存和双栈 TCP、UDP 新流。若换包未生效或结果不确定，维持隔离，保留原库、备份和保护标记，先核对安装版本和规则。不要直接降级覆盖活动库或执行退役。

1. 暂停提交新业务、隔离旧写入者，确认无在途写入、未核清轮次和待处置保护。记录插件及平台版本、设备资格、当前授权、声明、PF、风险和新流基线，分别保存原生配置和上述独立备份。对照目标包校验信息与资格清单。禁止把降级、跨格式或缺少对应资格的包当作等价替换。
2. 在维护窗口按已验收安装方式替换包。保留现有状态目录和锁。升级不执行退役、解绑或重新初始化。核对包版本与校验、原生 cron、configd、PF 调用点和接口事实。
3. 在恢复写入前执行 `php "$admin" compare-backup "$base/pre-upgrade"`。比对完整逻辑状态，包括 revision、声明、入口版本、保护、授权和退役标志。状态变化可能来自自主巡检，应停下核实差异，禁止为了比对通过覆盖活动库。升级前后的 PF、资格与业务流量还需独立复核。缺库、损坏、资格丢失或升级结果未知时维持隔离。

**1.0.1 → 1.0.2 的换包方式。** [隔离验收](m5a.md#102-草稿定向验收)在暂停写入者和巡检、完成第 1 步、核实目标包摘要、ABI、设备 PHP 分支与 SQLite3 依赖后，使用以下方式执行第 2 步。任何一步失败立即停止。不得用于降级或强制忽略依赖。旧版换包记录见 [1.0.0 → 1.0.1](https://github.com/c1emon/opnsense-external-nat/blob/bb84610b3259721d46b71f684c665cd2f1e9ef32/docs/p8c.md#同格式升级)。

```sh
(
  set -eu
  test "$(pkg query '%v' os-external-nat)" = 1.0.1
  pkg add -f ./os-external-nat-1.0.2.pkg
  test "$(pkg query '%v' os-external-nat)" = 1.0.2
  pkg check -s os-external-nat
)
```

完成第 3 步后恢复巡检，复核巡检时间和逐端点新流，再恢复写入并观察调谐。巡检间隔过长可能触发 Dynamic 地址重新稳定。

## 历史恢复

1. **先隔离数据网络及所有旧写入者**，核实在途请求已结束。保留现场库、锁内未决标记、当前配置、Controller 日志、Claim 与 VIP 责任。对照历史副本之后发生的删除、撤权、退役和保护事件。无法核清则保持隔离。已有永久退役事实时禁止使用较早副本恢复业务。
2. 校验历史独立副本，记录返回的 revision。执行 `php "$admin" prepare-restore "$base/pre-upgrade" "$base/recovery" "$revision"`。只在新工作区内处理复制件，保留删除意图、退役、事件和尝试版本，设置紧急停用，将其余声明变为 Stopped 并标记待核实撤销。原库、活动 PF 均不修改。退出成功并返回 installed=false 后，仅使用 recovery/ready。再次 verify-backup。不得使用 incomplete 或原始副本直接启动。
3. 在离线维护环境由管理员接管换库。停用所有写入、巡检、启动脚本和规则生成路径，保留旧目录，确认未决保护已独立核清，禁止把不同代的 SQLite 日志与库文件拼接。将已校验的 ready 整目录安装为 /usr/local/var/external-nat，复核属主权限。工具不执行在线覆盖、删除或自动回退。原生配置回退或整机快照也须从隔离环境启动，不能假设快照内的账号、设备授权和退役标志仍然有效。
4. 保持隔离，执行 `printf '%s' '{}' | php "$admin" emergency-disable` 并独立核实停用、逐项限制及撤销。读取当前 revision 后运行 `php "$admin" reset-restore-evidence "$revision"`，同时作废先前的地址连续性与管理观察缓存。重新巡检并独立检查 PF。存在未决风险时只继续核查和撤销，禁止沿用旧的稳定时间。
5. 重新核实管理员权限、API 身份、接口、授权和额度。对照集群当前身份、日志、VIP、版本与实际入口逐项复核。仅恢复受控管理链路，保持业务网络隔离。Deleting 和已退役项只清理。确认无遗漏后由管理员明确解除停用。仍获授权的声明由 Controller 显式 Restore，动态地址重新积累稳定证据。核对正反向新连接和真实目的端后再解除剩余隔离。不得凭缺库或入口暂时不可达提前释放 VIP。

未注册调用点的空库也可能因恢复或紧急停用处于停用状态。确认没有历史业务、事件、回退和未决风险后，先在 Maintenance 解除停用，再按[首次安装](#首次安装)从 Verify integration 开始注册，跳过初始化。解除时必须确认 PF 已启用，连续两次检查均证明调用点和专用锚完全缺席。已有记录、单侧残留、读取失败或结果不一致时停止，保持隔离。

## 永久退役与卸载

- 停止申请来源，冻结整台网关。先核清旧主、在途操作、历史回退和已有设备暂停事件，保留备份和责任清单。设备事件须在永久退役前修复并通过 Controller 协调解除，确认两侧回执。证据不足时保持隔离。永久退役后 Resume 被拒绝。若此后产生新的未决事件，保留隔离、证据和数据库，禁止强行卸载。
- 按配对 Controller 仓库 `external-nat-controller/docs/operations.md` 的「停机与退役」保留原身份清理通道。先重新核实设备状态，再通过 Maintenance 的永久确认或本机 retire 启动设备退役，确认 retiring 已持久化。逐项撤销和核实，待集群日志、旧请求、Claim 和 VIP 责任全部核清。正常网关由 Controller 自动完成退役，仅剩控制器侧暂停事件时还须显式提交 Retire。核对所有受管声明、孤儿规则、事件和其他风险均为空。最后停掉旧写者并撤销其连接权限。人工确认交接无法由单机命令代替。
- 通过 status 取得最新 revision。以下操作会清空本地授权与额度、停止注册调用点，必要时发起 **全局原生防火墙重载**。须有相应维护授权并确保没有并发的系统规则变更。

```sh
php "$admin" detach-anchors "$revision" --handoff-complete --reload-global-filter
php "$admin" verify-uninstall
```

- detach-anchors 要求已退役、无未清职责、无本地未决保护以及稳定的空锚或已完全缺席。持久提交后释放锁，再调用原生重载并独立核实。回执丢失先查状态和 verify-uninstall。注册关闭后，如 PF 尚有同名调用点，命令拒绝再次发起全局重载。管理员须在维护窗口重新核清归属和空锚状态，使用原生操作协调重载，再复核。
- 实测发现旧连接可能使 PF 暂时保留空锚名称，即使两类调用点已移除。此时保持隔离，核对名称、子锚与既有连接，等待状态自然过期再只读复核。不得为通过检查强行清连接。若名称仍在或归属不明，保留现场并停止卸载。
- inspect-anchors 检查仍挂载的空锚。verify-uninstall 检查本机已清配置、未再注册，且 PF 已启用、两类调用点及专用名称均缺席。localRemovalVerified=true 仅表示当时本机证据通过，controllerHandoffVerified=false 明确提示须另查集群侧。临卸载前重查，并确认没有旧写者。
- 管理员通过受控卸载流程删除插件包，核对包、定时任务、配置动作、菜单和 PF 调用点均已移除，核对旧入口无新流。独立 SQLite 目录保留退役事实，禁止自动清库。直接使用系统包管理器可绕过此操作流程，现有包后置钩子只更新 cron，不构成强制卸载拦截。卸载前检查失败必须停下。

## 本地复验

在插件仓库按 [PHP 回归说明](../tests/README.md)运行完整回归。另执行 `sh tests/p8c/run.sh`，用禁网只读容器和临时目录验证实际 CLI 路由、拒绝无效参数、备份回读、恢复准备及原库内容保持。模拟 PF 和同版本换包均不能替代正式版本升级资格。

## 隔离实测边界

在 OPNsense 26.7 CE Nano amd64 隔离 KVM 上，使用 0.10.0 实验资格包和单条静态 IPv4 TCP 映射，验证独立备份、同版本换包、停用副本离线换库、清除旧观察、显式 Restore、退役、解绑、卸载及重装。创建、换包、显式恢复后各有一次新流实收，停用、解除后未恢复等八处应阻断的检查均未建连。旧连接引用空锚期间，卸载检查拒绝，状态自然过期后复核通过。重装后仍保留退役事实。

原写者为本地测试夹具，未联接真实 Controller、LB 或 Claim。该轮不证明 1.0.0 跨版本升级、整机或 XML 回退、双栈动态恢复、集群交接、物理故障或绕过流程直接卸载的安全性。卸载后仅核对包路径、定时任务和 PF，未复验浏览器菜单缓存。
