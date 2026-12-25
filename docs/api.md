# External NAT API v1 接入契约

2026-12-25 · M1 插件侧契约 · [正式需求](requirements.md) · [可复用 JSON 样例](../contracts/v1/examples/README.md)

本文约定插件与 Controller 适配器之间的请求、响应和结论。设备行为遵循 Controller `6ab989a` 的 `docs/opnsense.md`。路径、字段、错误码及样例是本仓库提出的 v1 联调约定，尚未在 Controller 仓库采纳或通过 VM 验证。管理员页面及维护动作不属于此 API。

## 1. 传输与兼容

**跨仓库协调项。** 从预览包 0.2.3 起，所有插件侧 v1 路径统一使用 `/api/external_nat/v1/`，只接受该模块拼写，不提供旧路径别名或重定向。Controller 接入时须同步使用下表和共用样例中的路径。此项尚待双方联调，未修改 Controller 需求基线。

仅用 OPNsense 原生 HTTPS API、原生 API 用户的 key/secret Basic 认证和 ACL。客户端校验服务端身份，不在重定向时转发凭据。请求和成功响应使用 UTF-8 JSON，GET 无请求体，POST 顶层为对象。路径固定，禁止用户指定命令、PF 文本、设备文件或脚本参数。

**26.7 接入提示。** 对无请求体的 GET 省略 `Content-Type`，可发送 `Accept: application/json`。实测空 GET 携带 `Content-Type: application/json` 会被原生框架按 JSON 语法错误拒绝。带请求体的 GET 还可能在控制器之前收到 HTML 错误或请求流重置。仅对有 JSON 请求体的 POST 设置 JSON 内容类型。见[空 GET 请求头对照](m12-validation.md#复审补验-014)和[非空 GET 前端与动作复验](m12-validation.md#第三轮-013-审查修正复验)。

| 方法和路径 | ACL | 作用 |
| --- | --- | --- |
| GET `/api/external_nat/v1/capabilities` | 读取 | 发现兼容范围、权限和能力组合 |
| GET `/api/external_nat/v1/status` | 读取 | 轻量查看变化、健康、限制和事件 |
| POST `/api/external_nat/v1/interfaces` | 读取 | 按逻辑接口和地址族获取设备事实 |
| GET `/api/external_nat/v1/observe` | 读取 | 完整读取受管声明、逐项提交、PF 和未决风险 |
| POST `/api/external_nat/v1/check` | 读取 | 同一版本下逐项预检本地授权 |
| POST `/api/external_nat/v1/apply` | 受管写入 | 显式增量变更 |
| POST `/api/external_nat/v1/resume` | 受管写入 | 协调解除指定严重违规事件 |

前五项对应适配器内部 Observe，后两项对应 Apply。只读 POST 不落声明、不占额度、不刷新提交、不触发重放。读取中发现已证实的违规须交由独立的本地保护流程立即处置，查询方不能传入修复指令。保护动作使本次证据失效时，重取一致结果或标记不完整。

**兼容规则。** 路径中的 v1 为主版本。兼容增加可选响应字段，客户端忽略不认识的附加字段。缺必要字段、未知判定值或未知能力均不能据此开放或确认清理。改变既有含义、必填请求字段或安全判据须另行协调版本。插件版本独立发布。接口不兼容时仅在清理所需的读取和删除语义明确兼容且归属可核实时允许清理。不可达、404、403 或插件状态未知均不能推断清理完成。

### 共同字段

下文列出的字段默认必填，标明可选的可省略。数组为空仅在相应范围完整时证明没有对象。时间为带时区的 RFC 3339 字符串，未知时间为 null。判定值使用精确区分大小写的字符串。未声明可空的值不接受 null。请求拒绝未知字段、重复键和隐式类型转换。

| 字段 | 约定 |
| --- | --- |
| `apiVersion` | 插件 JSON 响应均带字符串 `v1` |
| `revision` | 插件 JSON 响应均带网关当前持久版本，十进制非负整数字符串，无多余前导零。无法可靠读取时为 null，禁止以它提交 |
| `expectedRevision` | check、apply、resume 请求必填，精确等于当前版本才受理，不允许通配 |
| `entryVersion` | 插件为每次实际开放尝试（含 Retry 和 Restore）分配的逐项版本，字符串。仅在该 ID 内比较，清理重建不可沿用旧提交证据 |
| `baseRevision` | 本次逐项开放所依据的请求版本。结合 ID、网络参数和逐项版本用于丢响应核对 |
| `changeToken` | 不透明变化标记，供 status 和 observe 比对，未知为 null。配置、保护、已发现的运行漂移或读取完整性变化须可发现。不能作为写入版本 |

所有写入与本地动作在单网关内协调。版本持久递增，可跳号，一批可多次推进。声明、授权、额度配置、影响恢复的保护状态及事件变化使旧请求失效。只读、无变化重试、访问时间、统计及普通巡检不推进版本。确认删除不存在的 ID 也必须推进版本。备份恢复可能回退版本，仍需人工隔离。

跨请求合并事实前核对相同网关、版本、身份和读取范围。不同版本重新读取。版本相同也须单独核实 PF、地址和调用点，观察期间事实不稳定且无法重读时标记对应范围不完整。版本冲突后重新 Observe、重新计算，禁止只改版本重发。 下文仅为比较历史事实先后而跨版本读取已持久化的记录，不用历史记录拼接当前快照。版本按十进制整数比较，不按字符串排序。

## 2. 能力、健康和接口地址

### capabilities

返回共同字段及下列字段。空能力列表不授予任何入口。

| 字段 | 类型和含义 |
| --- | --- |
| `pluginVersion`、`platformVersion` | 字符串，分别为安装包版本和 OPNsense 版本 |
| `apiVersions`、`cleanupVersions` | 互斥的版本字符串数组。前者完整兼容，后者仅兼容读取和纯删除。完整支持 v1 时示例为 `["v1"]` 和 `[]` |
| `permissions` | 当前账户有效权限数组，取 `Read`、`Write`。本地管理权限不通过本接口授予 |
| `profiles` | 实测支持的组合数组。每项为 `{family, mode, protocol, addressType, matchMode, multipleExternalEntries}`。前四项见第 3 节，DNAT 的 matchMode 固定 `Exact`，Firewall 为 null |
| `addressFacts` | 可完整提供动态地址筛选字段的族数组，取 `IPv4`、`IPv6`。每次读取仍检查完整性 |

仅清理版本允许前五个只读操作及 upsert 为空的 apply。混合批次、纯 upsert 和 resume 整次拒绝（403，插件可控时为 `CleanupOnly`），不部分执行删除。两集合重叠或目标版本均未列出时，不据此发起任何写入，保留清理责任并复核兼容性。

每个组合的 `multipleExternalEntries` 为 `Addresses`、`Ports`、`Combined` 的子集，空数组仅单入口。多址和多端口不能推导混合能力。不能把不同组合中的维度拼接。Controller 另取管理员声明、实现支持及接入许可的交集。M1 只需静态 IPv4 TCP DNAT 组合，未验证的能力不公布。

### status

返回共同字段、`changeToken` 和以下字段。即使无任何声明也必须可查。

| 字段 | 约定 |
| --- | --- |
| `health`、`reasons` | `Healthy / Degraded / Unknown` 和原因码数组。健康不替代逐项核对 |
| `lastInspectionAt`、`lastAccessAt` | 最近完成巡检和最近 Controller 访问时刻，仅用于观察 |
| `capacity` | `{used, limit}`，均为非负整数，不可知的值为 null。used 可超过调低后的 limit |
| `protection` | 与 observe 共用下文的网关保护对象 |

Controller 默认每 30 秒查变化，动态组另默认每 30 秒检查地址，完整核对默认每 5 分钟。变化、重连或未决风险可提前触发完整核对。轻量查询不刷新完整核对时间。插件本地默认每分钟巡检，两端互不依赖。

### interfaces

请求为 `{"queries":[{"interface":"wan","family":"IPv6"}]}`，queries 为非空且不重复的组合。仅允许管理员授权的逻辑接口。未知或无权的查询不得暴露其他接口信息。返回共同字段及 `interfaces[]`，每个请求组合恰好一项。

- `interface`、`family` 原样标识查询。实际设备名 `device` 为字符串或 null。链路 `link` 取 `Up / Down / Unknown`，分族就绪 `readiness` 取 `Ready / NotReady / Unknown`。
- `complete` 为该组合读取是否完整的布尔值，`reasons` 为原因码数组，`observedAt` 为采集时刻。仅允许在链路 Up、该族 Ready、读取完整且证据可信时解释空集或地址消失。断线、重建、超时和解析失败不能据此宣布旧址失效。
- `addresses[]` 每项含规范化主机 `address` 和整数 `prefixLength`。IPv6 另含 `flags` 对象，其 `temporary`、`deprecated`、`tentative`、`duplicated`、`detached`、`anycast` 分别为布尔值或 null。未知不能按 false 处理。
- IPv6 每项另含 `preferredLifetime` 和 `validLifetime`，各为 `{kind, seconds}`。kind 为 `Finite` 时 seconds 为正整数，`Expired` 为 0，`Infinite` 和 `Unknown` 为 null。缺少关键标志或寿命无法判断时对应读取不完整。PD 不列为地址。

**动态地址排序。** 完整的 interfaces 观察须在同一持久版本内开始并结束。采集前读取版本，结束后复查，跨版本则重采或标为不完整。Controller 在同一网关和组身份、接口、族、IP 下记录本轮首次合规观察的响应 revision 和实际开始时间。期满后须再次成功复核，不得以版本递增代替等待。

**同版本的连续观察。** 地址可在 revision 不变时变化，尤其在还没有任何声明时。轻量和完整检查共用同一实际网关、逻辑接口、地址族的串行读取顺序。超时或切主后废弃原请求的迟到响应。即使 observedAt 为空或版本相同，也不得用较早的含址结果覆盖后来确认的消失。顺序存疑时重读，仅对无可信依据的地址从新的可信采集开始计时。

若旧声明有 `invalidatedRevision`，仅在首次观察已看到该失效版本或其后继版本、且采集确实在失效登记后开始时，才能认作新一轮。相等时依赖上述采集顺序，禁止用迟到或缓存的地址结果套用新版本。首次观察早于失效时，即使末次复核版本更大也须重新计时。缺少可信顺序、版本回退或身份不明时，只对该地址重新等待并遵循备份隔离要求。

## 3. 入口和本地预检

`Entry` 是持久声明。`Candidate` 在相同扁平结构上为 DNAT 增加本次请求的 `addressPolicy`。请求示例见[创建与撤销](../contracts/v1/examples/create-delete.json)。

| 字段 | 类型与约束 |
| --- | --- |
| `id` | Controller 生成的不透明、区分大小写的 ASCII 标识，1–128 字节，字符限字母、数字、点、下划线和连字符。按字节升序分配新增额度 |
| `family`、`interface` | `IPv4 / IPv6` 和系统已定义的逻辑接口标识，禁止传运行设备名代替逻辑接口 |
| `mode`、`protocol` | `DNAT / Firewall` 和 `TCP / UDP` |
| `addressType` | DNAT 为 `Static / Dynamic`，Firewall 为 `Direct`。表示地址来源，与公网或私网分类无关 |
| `externalAddress`、`targetAddress` | 同族 IP 主机字面值，无前缀、区域标识或名称。按地址二进制值比较，响应使用 IPv4 点分十进制或 RFC 5952 IPv6 |
| `externalPort`、`targetPort` | JSON 整数 1–65535。一次一个固定端口，列表和范围由 Controller 展开 |
| `metadata` | 可选对象，仅含可选的 `owner`、`description`，各为不含控制字符的 UTF-8 展示文本，分别至多 128、256 字节。不得包含敏感内容 |

从 family 到 targetPort 的网络字段均不可变。ID 由调用方按原身份计算，插件不解析其构成。无调用方指定的标签、优先级或 Native 选择器。

**仅请求字段。** check 及 Create、Retry、Restore 使用 Candidate。DNAT 必须显式传 `addressPolicy`（`GlobalUnicast` 或 `AllowPrivate`），Firewall 不传。Update 使用 Entry，禁止传策略。预检和实际开放分别按当次策略校验地址类别及本地权限。策略不落盘，不参与 ID、幂等或配置匹配，observe 不回传。仅改变平台策略不改写仍合规的存量，失去资格时 Controller 按旧 ID 删除。

**check 请求**为 `{expectedRevision, candidates: Candidate[]}`。非空，按 ID 唯一。响应为共同字段及 `results[]`，每项含 `id`、`decision`（`Allow / Deny / Unknown`）、`reason`（允许时 null，否则原因码）。判定涉及候选的地址范围和本地授权，不预占、不执行入口仲裁、不保证提交成功。授权读取异常返回 Unknown。首次明确拒绝者不参与竞争，未知可能改变仲裁时仅阻塞相关项。已停止的原占用始终单独核对。

## 4. observe 与证据

返回共同字段、`changeToken`、`protection`、`coverage`、`hooks`、`entries[]`、`risks[]`、`conflicts[]`。v1 一次返回全量受管范围，不接受差集删除。流量授权收紧不能隐藏旧项。数组按身份关联，不依赖顺序。

### 网关保护与可见范围

- `protection` 为 `{complete, emergencyDisabled, retiring, incidents}`。complete 为布尔值。紧急停用和退役开关各为布尔值，未知时为 null 且 complete 为 false。incidents 是所有未解除事件数组。缺项或不完整不能推断已解除。
- 每个事件含 `eventId`（不可复用的字符串）、`type`（`UnexpectedPort / IsolationViolation`）、`revision`（持久登记版本）、`detectedAt`、`entryIds`（可空数组）、`evidence`（非空偏差对象数组）。事件内每条偏差另须包含 `expected`，仅列判定所需的预期字段，使用 Entry 或实际规则的同名字段和类型。错误端口至少给出预期 externalPort 和实际入口端口。隔离违规给出被违反的具体条件，无对应许可时可用 `{"allowed":false}`。连同实际规则或可核实的偏差独立保存，删除声明后仍可比对。
- `coverage` 含 `declarations`、`commits`、`runtime`、`pending`、`conflicts` 五个布尔值及 `reasons` 原因码数组。分别表达持久声明、提交记录、主调用点和专用规则、在途及恢复风险、预留范围内可见冲突的读取完整性。false 时该范围缺项不能作否定证据。可独立核实的其他事实继续返回。
- `hooks` 为 `{rdr, filter}`，各为 `{anchor, placement, count, order}`。anchor 是实际专用名称（0.2.2 起预期为 `external-nat`），placement 为 `Tail / Other`，count 为已读主规则内可见的调用次数，缺失值用 null。order 取 `Match / Missing / Different / Unknown`。启用须两者同名、各一次、位置和顺序正确。其他独立 Anchor 内的引用由管理员排除。
- `conflicts[]` 每项只含受影响的 `interface, family, protocol, externalAddress, externalPort, reason`，目标为预留范围内可见的占用，不能导出管理员规则。无法准确界定时相关字段为 null，标记 conflicts 覆盖不完整。不扫描全机监听服务。

**事件登记失败。** 仍在运行的插件须在 status 和 observe 返回 `protection.complete=false`，incidents 保留所有已知事件，未落盘事件用同一 eventId 和 `revision:null` 报告已知证据。status 同时报告 Degraded、GatewayPaused 和 SaveFailed，observe 在 risks 中列出 Gateway 范围的 SaveFailed。不得以空清单暗示已解除。根 revision 只表示可靠读到的持久版本，不能充当未登记事件的版本。登记失败期间禁止新增、恢复和 resume，仍可安全清理。重试持久登记成功后推进版本并保留原事件 ID。无法验证保护状态时，Controller 保留限制并告警，不根据不完整结果完成解除。

**逐项停止与事件的一致性。** 同次保存事件及关联声明的停止原因和偏差。原成功项进入 Stopped，Pending 保持核清流程并附加 RecoveryBlocked，Deleting 继续禁止恢复。重启、保存中断或复验时，按事件证据中的原 ID、逐项版本复核保护。若事件已登记但逐项保护缺失，保留事件原登记版本，令 protection.complete=false，按上述保存失败处理，禁止把 PF 已撤净当作修复许可。先补齐并持久核实停止依据，推进网关版本，再接受新版本的解除请求。已核清删除的项不用重建。身份存疑时保持暂停，不覆盖其他版本。

### 逐入口记录

| 字段 | 说明 |
| --- | --- |
| `entry` | 持久 Entry |
| `phase` | `Pending / Committed / Paused / Stopped / Deleting`，仅指插件处理进度 |
| `reasons` | 可并存的原因码数组。已确认的 `AddressInvalidated` 随旧声明保留至删除，不得被后续原因覆盖 |
| `invalidatedRevision` | 仅在已确认地址失效时出现且必填。最近一次新失效事实持久登记后的版本字符串，登记未证实则为 null，声明覆盖不完整且不得确认删除。重复读到同一次持续失效不刷新版本 |
| `entryVersion`、`baseRevision` | 本次开放版本和对应请求版本，无法读取时为 null 并标注覆盖不完整 |
| `commit` | `{entryVersion, result, appliedAt}`，result 为 `Succeeded / Failed / Pending / Unknown`，appliedAt 仅在该版本成功且时刻可信时有值。无可核实记录时 result 为 Unknown，不能借用旧版本 |
| `runtime` | `{result, checkedAt, rules}`。result 为 `Match / Missing / Different / Unknown`，rules 为实际规则数组 |
| `deviations` | 与 ID 关联的偏差对象数组，实际 PF 已纠正时仍可有历史事实 |

Paused 可在条件恢复后本地重验原成功版本。Stopped 需要明确恢复，已确认地址失效的旧声明必须先删除。Deleting 禁止恢复。phase、commit 和 runtime 独立，停止后历史提交仍可查，当前 PF 可能仍在撤销。

**紧急停用。** 原 Committed、Paused、Stopped 转为或保持 Stopped，原 Pending、Deleting 保持各自进度。逐项持久附加 `RecoveryBlocked`，保留其他原因及地址失效依据。解除开关不移除标记。受此限制的 Pending 即使从未成功，也必须先核清失败，再走 Restore。Deleting 与已失效项只允许继续清理。仅显式恢复成功或删除完成清除标记。

**Pending 核清。** 不通过重启、巡检或无关批次启用。显式恢复进入 Pending 时必须持久保留原停止依据和 RecoveryBlocked，直至恢复成功或删除完成。以同一 entryVersion 为准：

| 观察 | commit.result | 处理 |
| --- | --- | --- |
| 有执行者，操作仍在进行 | Pending | 列出 PendingOperation，等待 |
| 执行者、持久结果、运行副作用或撤销未核清 | Unknown | 保留对应 risks，核查并重试安全撤销，不开放 |
| 确认未成功、无执行者、未确认开放已撤净且无可恢复残留 | Failed | 仍为 Pending，持久记录失败并推进版本，清除该次已核清的风险，不清除其他限制 |

上述三种情形 appliedAt 均为 null。仅完整核对相应声明、提交、实际 PF 和在途影响后，Failed 且无相关未决风险的原创建可 Retry，带 RecoveryBlocked 的只能显式 Restore。明确删除仍可先登记禁止恢复，防止等待失败结论阻塞安全撤销。

**实际规则。** rules 每项含 `kind`（`Rdr / Filter`）、`anchor, device, family, direction, protocol, source, sourcePort, destination, destinationPort, action, translation, tag, tagged, quick, state, replyTo, label`。direction 取 `In / Out / Any`，action 取 `Rdr / Pass / Block`，state 为实际 PF 状态选项字符串。source、destination 为规范 IP、CIDR 或 `any`，端口为整数或 `any`。translation 为 `{address, port}`，replyTo 为 `{device, gateway}`，quick 为布尔值，标记和标签为字符串。未使用的选项为 null。无法解析的必要条件或未表达的额外限制不得按选项缺省处理，须标记 Unknown 和覆盖不完整。

DNAT 必须同时核实匹配外部入口的转换规则和仅匹配对应标签及转换后目标的入站放行，Firewall 仅核实直连过滤。缺一条即不能判 Match。缺失调用点不能证明清理。明确偏差即使其他条件未知也须报告已有事实。

**完整运行清单。** coverage.runtime 为 true 须已读取两处主调用点，并遍历专用 Anchor 全部转换和过滤规则，包括零声明时。每条当前规则（含重复项）都须出现在 `entries[].runtime.rules` 或未核清的 `risks[].deviations[].actualRules`。共享规则按各依赖入口返回，不遗漏额外副本。无 ID 的孤立放行和残留转换按 Anchor 风险列出，即使没有实际转发目标也要返回规则。不能穷尽、归类或解析时置 false，列出 EvidenceIncomplete，禁止以缺项确认清理。完整读到残留可为 true，但相关风险仍阻止清理。历史偏差或事件证据不计入当前规则清单。

**偏差对象。** 包含 `entryId, entryVersion, detectedAt, reason, actualRules, actualTarget, withdrawal`。无法关联时前两项为 null。actualRules 为实际偏差规则数组，actualTarget 为已知的 `{address, protocol, port}` 或 null，withdrawal 为 `Required / Verified / Unknown`。在可判定时必须保留实际目标，不能用声明目标替代。关联偏差保留至显式恢复成功或删除完成。无 ID 偏差在核清前通过 risks 返回，核清后可回收，不保证补送。严重违规事件独立保留。

**未决风险。** risks 每项为 `{scope, entryIds, reason, deviations}`。scope 取 `Entries / Anchor / Gateway`，影响不明确时扩大到实际可能受影响的范围。entryIds 可为空，deviations 为偏差数组。须覆盖在途写入、未确认开放、待撤销规则、可恢复残留和无法归属的错误转发。已确认撤净的历史偏差不单独表示仍在转发。

### Controller 如何使用

| 结论 | 必要依据 |
| --- | --- |
| Eligible | Controller 综合业务条件及本地事实。明确撤权或错误目标为 False，条件未知为 Unknown。容量不足本身不推翻资格 |
| ConfigSynced | 当前完整声明及归属与原预期一致。缺失或偏差为 False，证据不足为 Unknown |
| Applied | 同一逐项版本持久成功、无反证和相关未决，且结果已写入 Controller 的映射 Secret。明确失败或已停转为 False，结果不明为 Unknown |
| RuntimeVerified | 直接核对适用调用点及完整 PF。明确缺失或差异为 False，证据不足为 Unknown。仅后续 PF 查询超时不单独推翻已有可信提交 |

`lastAppliedAt` 取同版本实际成功时间。仅首次建立或显式恢复成功更新。Controller 的 `lastCheckedAt` 仅在本项完整、成功、一致且无未决的核对后更新。读取失败保留已有可信时间，缺失时留空。两者都不能用 HTTP 响应时间代替。

## 5. apply

请求为 `{expectedRevision, upsert, delete}`。两个数组必填，合计至少一项。upsert 元素为 `{intent, entry}`，entry 的结构按第 3 节区分 Candidate 和 Entry。delete 元素为原 ID 字符串，不接受通配。重复或交叉 ID 整批拒绝。只处理列明的变更，未列出项保持原责任。

| intent | 允许行为 |
| --- | --- |
| `Create` | 建立不存在的声明。已有相同声明返回当前结果，不重新开放 |
| `Retry` | 仅重试已核清失败且无恢复限制的原创建。缺失 ID 拒绝。已成功则幂等，已停止返回停止原因，RecoveryBlocked 禁止普通重试 |
| `Update` | 只更新已有项的展示信息。省略 metadata 保留原值，传入时整体替换，空对象清空。不得改变策略、开放状态或提交时间 |
| `Restore` | 对同 ID 的 Stopped 项或带 RecoveryBlocked 且已核清失败的 Pending 项显式重新授权。其他限制须已排除，按新建要求提交。已生效的相同请求不重复加载 |

先按当前版本检查整批，再核清既有操作，优先安全删除，随后按本地前提及额度接收合法新增。拒绝单项不回滚其他独立结果。提交包含两次持久化边界，详见[写入与清理](requirements.md#4-写入核实与清理)。

**增量与本地修复分开。** 远程提交只能开放本批列明且获准的入口。重建 Anchor 时，未列项只原样保留已核实正在运行、匹配成功版本且允许继续运行的规则，不能补回缺失项或重放漂移项。无法安全分离时报告风险。发现违规仍立即保护。提交结束后立即独立触发缺失修复，重新核对当前事实及版本，不能绕过任何禁止恢复条件。响应的 revision、results、effects 和 risks 对应本次批次结束时的事实，不包含后续独立修复。修复改变运行事实须更新 changeToken，若另有持久状态变化还须推进 revision。

同 ID 的不可变参数不符时优先返回 `IdMismatch`，不能隐式替换。只有 Update 修改已有展示字段，其他意图显式传入不同 metadata 时拒绝为 `InvalidEntry`。已停止项收到普通创建或重试返回 `Unchanged` 和 `Stopped`，不能解释为已生效。Pending 带 RecoveryBlocked 时普通 Retry 返回 Rejected 和 RecoveryBlocked，不得越过核清步骤。对其他未核清的开放操作返回 `PendingOperation` 并列出风险。每次实际重新进入开放流程（含允许的 Retry）使用新的 entryVersion 和本次请求的 baseRevision，幂等返回保留原值。

### 逐项响应

HTTP 200 返回共同字段及 `results[]` 和 `risks[]`。每个请求 ID 恰有一个结果。按 ID 关联，一项成功不能补齐另一项。risks 结构同 observe，包含本批可能连带影响的未决范围。

| 字段 | 约定 |
| --- | --- |
| `id`、`operation` | 原 ID 及 `Create / Retry / Update / Restore / Delete` |
| `outcome` | `Committed` 已持久确认开放，`Unchanged` 未变，`Updated` 仅更新属性，`Deleted` 已核实删除，`Deferred` 已撤净但等待失效依据交接，`Rejected` 未接纳，`Failed` 确认未成功但可能留有 Pending，`Unknown` 操作结果不明 |
| `entryVersion`、`appliedAt` | 关联的逐项版本和可信提交时刻。拒绝或删除无新提交时可均为 null。不能从全局版本推断 |
| `reason` | 成功无异常时 null，其他为稳定原因码 |
| `effects` | 已知副作用数组，值见下文。空数组仅表示无已知副作用，不能消除 Unknown |

effects 可取 `PendingSaved`、`AnchorLoaded`、`CommitSaved`、`MetadataSaved`、`RecoveryBlocked`、`WithdrawalVerified`、`DeclarationRemoved`、`RevisionAdvanced`。effects 不替代后续核对。删除不存在的 ID 时也须持久推进版本，并核清在途操作后方可返回 Deleted。若整个操作结果无法可靠表达，客户端须将受影响项作为未决重查。

**响应丢失。** Controller 持有写前登记的 ID、原期望、请求版本和操作意图。重读完整 observe，对比不可变字段、baseRevision、entryVersion、commit、实际 PF 及 risks。相同请求的幂等结果可沿用已核实的原成功版本，但不得伪造一次新提交。无法证明则保留责任，不直接重放。插件无需保存全量请求历史。

**删除核清。** 即使创建超时且未查到 ID，仍须按最新版本显式删除，确认持久版本已越过旧请求，完整读回声明、两类运行对象和可恢复残留均消失，其他合法入口完好。删除回执丢失后若无法确认旧请求已失效，先核清在途影响，再按原身份重新计算删除。插件不决定 VIP 释放。

### 删除期间的动态地址失效

- 受理前已登记失效，旧 expectedRevision 整批返回 409。Controller 先完整读取对应事实，持久保存其身份和失效版本，作废旧稳定结果或保留可恢复的作废依据，再按当前版本删除。
- 受理后到最终移除声明前，新确认失效与最终移除必须串行判定。先禁止恢复并立即尝试撤销，再保留 Deleting、AddressInvalidated 和新 invalidatedRevision，推进版本。另加持久原因 `InvalidationPending`，禁止巡检、重启或原请求自行移除声明。与已执行的副作用一起逐项返回 HTTP 200、`outcome: "Deferred"`、`reason: "InvalidationPending"`，risks 列出对应 ID。撤销未证实或存储失败时另保留实际风险，结果不明返回 Unknown，绝不报 Deleted。
- Controller 须从完整 observe 读取该 ID 和最新失效依据并持久登记，不能只从 status 换版本。再次按该快照 revision 显式删除同一 ID 即表示已接收依据，无需另设确认接口。正常远程清理中仅此请求可解除 InvalidationPending，仍须核清所有副作用才可删除。期间若又有新失效，重复上述交接。普通删除不增加步骤。
- 仅当历史备份恢复出的孤儿已失去可恢复的申请身份时，保留[管理员本地强制清理例外](requirements.md#6-管理维护和交付)。须先隔离并完成紧急停用，逐项核清，解除隔离前作废相关地址旧稳定依据。v1 不提供绕过交接或强制清理的请求。

## 6. resume

请求为 `{"expectedRevision":"27","eventId":"event-7"}`。Controller 须先按网关 UID、插件事件和管理操作 UID 在网关状态持久登记解除意图，不要求存在映射或映射 Secret。设备核对版本、事件仍有效、违规已纠正且可复验，成功仅移除此事件并持久推进版本。

响应为共同字段及 `eventId`、`outcome`（`Resolved / Rejected / Unknown`）、`reason`（成功为 null）、`protection`。事件或版本不符按第 7 节处理。解除结果未知或响应丢失时按原操作重读完整 protection，确认该事件已解除才完成 Controller 侧回写。新事件使用独立标识，旧请求不能解除新事件。其他限制继续生效，不重开停止项，不解除紧急停用，不代表已清理。保护信息不完整、事件登记未持久化或关联停止依据未核清时不得执行解除，能明确拒绝时返回 Rejected 和 EvidenceIncomplete。

## 7. 错误和恢复动作

HTTP 状态表示请求层结果。插件可控的整批拒绝返回共同字段和 `error: {code}`。认证层、代理和框架可能返回其他格式，客户端不能假定所有错误均有 JSON。已发生副作用时不得将整批伪装为未接纳。

| HTTP | 原因码或场景 | 客户端动作 |
| --- | --- | --- |
| 200 | 读取或处理完成，可含部分失败、未知或不完整 | 逐项核对 outcome、覆盖和风险 |
| 400 | `InvalidRequest / DuplicateId` | 请求或身份集合有歧义，整批未执行，修正后再计算 |
| 401 / 403 | 原生认证或 ACL 拒绝 | 核实凭据和权限，保留原责任，不推断设备为空 |
| 403 且返回 `LocalDenied` | 已通过原生权限检查，但插件本地策略未授权接口查询 | 返回当前 revision，不返回接口或地址。由网关管理员核实本地读取授权。保留原责任，不推断地址消失 |
| 404 / 405 | 插件、版本、路径或方法不可用 | 重查兼容范围，禁止回退普通 API |
| 409 | `RevisionConflict / EventMismatch` | 整次过期或事件不匹配，未执行。重读后重新计算，禁止用新事件替换旧确认 |
| 429 / 5xx、断连、非预期响应 | 限流、服务异常或结果未知 | 遵守设备退避，写入先核实影响，不能推断未执行 |

网络参数或授权问题能定位到唯一条目时逐项返回原因。结构无法解析、缺失身份或无法确定操作集合时才整批拒绝。客户端按下表处理原因，不解析自然语言错误。

| 原因码 | 含义及恢复条件 |
| --- | --- |
| `InvalidEntry / UnsupportedProfile / AddressDenied` | 不合规参数、能力或地址。纠正条件，不替换端口或模式 |
| `LocalDenied / PolicyUnreadable` | 明确拒绝或无法判断。前者对存量停止保留，后者禁止扩大开放 |
| `IdMismatch / NotFound / EntryConflict / AdminConflict` | 核对身份、占用及可见冲突，不覆盖、不盲删 |
| `CapacityExceeded` | 未接纳新增，等待释放后重算 |
| `LinkDown / NotReady / AddressInvalidated / EvidenceIncomplete` | 区分暂时未就绪、明确失效和证据不足。只有可信失效才能作废地址依据 |
| `InvalidationPending` | 读取并持久登记失效事实，按当前版本再次显式删除 |
| `HookInvalid / RuleMissing / RuleModified / UnknownRule` | 报告缺失、改写或额外规则，按本地保护条件修复或停止 |
| `Stopped / RecoveryBlocked / EmergencyDisabled / Retiring / GatewayPaused` | 读取实际限制。普通重试不能越过限制 |
| `PendingOperation / SaveFailed / PreflightFailed / LoadFailed / VerifyFailed / WithdrawalUnverified` | 核清声明、PF 和连带影响。最终保存失败撤销未确认开放 |
| `UnexpectedPort / IsolationViolation / ViolationPresent` | 证实违规时创建独立事件，复验仍违规拒绝解除 |

未识别的错误按未知处理，保留已知事实和保护责任。管理接口的原始响应和完整设备细节不得直接写入业务状态、事件、日志或指标。

### 设备退避

首版插件不主动限流。Controller 收到 429、503 等带有效 [Retry-After](https://www.rfc-editor.org/rfc/rfc9110.html#section-10.2.3) 的响应时，接受非负十进制秒数（从收到响应起计）或 HTTP 日期（绝对时间）。按网关和范围持久记录最早重试时间，取现有限制、该时间和正常错误退避中较晚者。重复错误、切主、重启、申请撤回和 Resume 均不能缩短限制。

仅当设备已有可信约定明确指定仅写入受限时，暂停 apply 和 resume，允许只读核对。标准响应头本身不表示范围，默认暂停该网关全部管理请求，包括轮询和远程删除。缺失或无效的等待值沿用正常错误退避，不虚构设备期限。其他网关、本地保护和 Controller 的失效登记继续。退避到期先核实未决影响，不能直接重放结果不明的写入。
