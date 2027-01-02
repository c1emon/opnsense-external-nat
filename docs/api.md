# OPNsense 的 Gateway API v1 接入

**Gateway API v1（Stable）**。双方以 Controller 提交 `f993a8e04e46499668cffcdb8cef836fcb0897e0` 的[定版契约](https://github.com/c1emon/external-nat-controller/blob/f993a8e04e46499668cffcdb8cef836fcb0897e0/docs/gateway-api.md)和[共用 JSON 样例](https://github.com/c1emon/external-nat-controller/blob/f993a8e04e46499668cffcdb8cef836fcb0897e0/contracts/gateway/v1/examples/README.md)为基线。插件 1.0.0 已使用相同的线上协议，定版无需更新插件或迁移 SQLite。

历史记录中的 v1-d2 是定版前的文档修订。P2 基线为 Controller `57be50b`。[M4A 验收](m4a-acceptance.md)采用 Controller `b2fe227` 的契约与样例。后续联验和发布时双方记录同一契约提交。线上仍用 `apiVersion: "v1"`，修订号不参与版本协商或网关 revision。本文说明 OPNsense 绑定及分阶段支持范围。不接受旧草案请求。

## 多 Anchor 环境的证据范围（插件 1.0.1）

沿用 Gateway API v1 与 SQLite v11。接纳、同版提交与运行 Match 分别核实，均不证明实际公网可达。observe 的 coverage 仍描述受管声明、运行及风险。内部冲突检查仅覆盖主规则可见的相关转换，独立 Anchor 内部规则由管理员协调。IPv6 Firewall 检查主规则直接转换的原入口和转换后目标，独立插件的重定向也可能命中该目标放行规则。

WithdrawalVerified 只针对已核实的受管撤销。其他规则仍可能接收新连接。清理和 Claim 交接继续核对原身份、完整观察、迟到请求及可恢复风险。管理页提供的独立调用统计不参与 Gateway API 健康或能力判定。

## C7.8 平台信息

[平台覆盖提示](c7-compatibility.md)只通过管理状态返回。Gateway API 的 platformVersion 仍报告实际版本。设备身份、插件构建、能力和本地授权继续独立核验。下文旧实验包的版本限定仅描述各阶段实测条件。

Full 仅表示满足对应版本[构建资格](c7-compatibility.md)的协议行为。1.0.2 与 Controller 1.1.0 的[隔离验收](m5a.md#发布判断)在定向范围内有保留通过。下文 P4 的历史包判据不授予当前版本实机或生产资格。[M5A](m5a.md) 中 1.0.0 的结论仅适用于该制品，1.0.1 的验收范围见[对应记录](m5a.md#101-草稿定向补验)。

## P6 动态入口

[M4A.5](m4a-acceptance.md) 沿用 v1-d2。Dynamic 仅适用于 DNAT。check、apply 和 observe 中的逻辑声明均省略 externalAddress。接纳回执证明声明已保存，实际地址、版本、提交和运行结果由 observe 逐址返回。无地址、歧义或仅等待稳定时不生成占位入口。接口查询和业务结果分开披露。该阶段的历史候选包未启用 Dynamic。

对照 [dynamic-follow](../../external-nat-controller/contracts/gateway/v1/examples/dynamic-follow.json) 的两次同址观察。快速重拨后原入口仍匹配，保留 endpointVersion 和 appliedAt。确认退出并撤净后，同址重建换实际版本，成功时记录新时间。两种情况均保留 mappingVersion 和 baseRevision。等待与退出见[共同契约](../../external-nat-controller/docs/gateway-api.md#observe)。

## P5 直连约定

[M4A.3](m4a-acceptance.md) 继续使用 v1-d2。授权和能力按 family、mode、protocol、addressType 四项完整匹配。Firewall 使用 IPv6 / Firewall / TCP 或 UDP / Direct。仅有直连授权时，interfaces 不提供该族 WAN 地址。样例中的合格能力仅供模拟。[0.9.0 最终实验包](m4a-acceptance.md)在限定平台按授权公布四种静态 DNAT 和两种 Direct 组合，`multipleExternalEntries` 均为空。Full 不等于六项均获授权。

## P5 静态 IPv4 范围

0.7.0 沿用 v1-d2 和 Controller `b1866cc` 的[同号示例](../../external-nat-controller/contracts/gateway/v1/examples/static-tcp-udp.json)。IPv4 Static DNAT 的 TCP 和 UDP 是两项独立组合，`multipleExternalEntries` 均为空。只从已启用且已通过设备验证的组合生成 profiles。[0.7.0 最终实验包](m4a-acceptance.md)按授权分别公布 TCP、UDP 或两者。无授权或未登记 Anchor 时列表为空。候选包保持 `Unsupported`，Controller 不得向候选包联写。

每项申请在同一条授权中匹配协议和其余条件。两个协议共用端口时分别占用逻辑和实际额度。PF 回读按实测协议匹配 rdr、过滤规则和标签。单边协议偏差停止受影响声明，按实测协议记录风险。若关联标签下证实另一协议的完整开放，登记 IsolationViolation。历史事件缺少协议时，解除前保守核对两种协议的残留。

## P5 双栈约定

沿用 v1-d2 的[双栈样例](../../external-nat-controller/contracts/gateway/v1/examples/static-dual-stack.json)与[验收条件](../../external-nat-controller/docs/m4a-acceptance.md#m4a2)。同一逻辑 WAN 可分别授权 IPv4 和 IPv6。按每条规则允许的完整族、模式、协议和来源组合公布已验证能力。跨规则仅合并完整组合，禁止把不同规则的协议和族重新配对。

`interfaces` 按接口与族精确筛选。查询包含未授权或不存在的组合时整批拒绝。采集不可信的获准组合返回 Unknown，其他可确定的组合照常返回。采样时间和剩余寿命的自然递减不触发令牌变化，资格变化必须可见。外部 ULA 的限制见[地址资格](requirements.md)。样例中的 Full 仅表示模拟设备条件。[0.8.1 最终实验包](m4a-acceptance.md)仅在核心产品 `opnsense` 26.7 和插件 `os-external-nat` 0.8.1 均为 amd64 时报告 Full。候选包、其他产品或版本及架构不符时为 Unsupported，profiles 为空。最终包仅公布已授权且已登记 Anchor 的单入口静态同族 DNAT 组合，`multipleExternalEntries` 为空。

## 传输与权限

仅用 OPNsense 原生 HTTPS API、原生 API 用户的 key/secret Basic 认证和 ACL。客户端校验服务端身份，不在重定向时转发凭据。请求和成功响应使用 UTF-8 JSON，GET 无请求体，POST 顶层为对象。路径固定，禁止用户指定命令、PF 文本、设备文件或脚本参数。

**26.7 接入提示。** 对无请求体的 GET 省略 `Content-Type`，可发送 `Accept: application/json`。实测空 GET 携带 `Content-Type: application/json` 会被原生框架按 JSON 语法错误拒绝。带请求体的 GET 还可能在控制器之前收到 HTML 错误或请求流重置。仅对有 JSON 请求体的 POST 设置 JSON 内容类型。见[空 GET 请求头对照](m1-validation.md#m12-存储与权限)和[非空 GET 前端与动作复验](m1-validation.md#m12-存储与权限)。

| 方法和路径 | ACL | 作用 |
| --- | --- | --- |
| GET `/api/external_nat/v1/capabilities` | 读取 | 发现兼容范围、权限和能力组合 |
| GET `/api/external_nat/v1/status` | 读取 | 轻量查看变化、健康、限制和事件 |
| POST `/api/external_nat/v1/interfaces` | 读取 | 枚举授权接口的 IP 或按逻辑接口及族过滤 |
| GET `/api/external_nat/v1/observe` | 读取 | 获取逻辑声明、规范化实际结果、保护和风险 |
| POST `/api/external_nat/v1/check` | 读取 | 同一版本下逐项预检本地授权 |
| POST `/api/external_nat/v1/apply` | 受管写入 | 显式增量变更 |
| POST `/api/external_nat/v1/resume` | 受管写入 | 协调解除指定严重违规事件 |

原生 ACL 分离 Read、Write 和 Settings，P4 增加统一的 Maintenance。Controller 只获前两项。Controller 不得直接操作 configd、修改设置或调用管理员强制清理。读请求不携带修复命令。原生认证、ACL 和传输层可能提前终止而无 JSON，不能据此确定是否提交。兼容、错误、退避及重查均按[共同规则](../../external-nat-controller/docs/gateway-api.md#错误与退避)。

## 兼容等级与退避

1.0.2 在 Gateway v1 的 capabilities、status、interfaces、check、observe 入口增加[有限取锁等待](design.md#写入顺序与锁)。每次请求共用 500 ms 取锁预算，只有明确的文件锁竞争才会等待。apply 和 resume 仍立即尝试一次。耗尽预算继续返回 HTTP 503、`revision: null` 和 `EvidenceIncomplete`，不增加 Retry-After 或新协议字段。1.0.1 遇锁竞争立即失败。

等待后照常校验最新 revision，check 版本过期返回 409。interfaces 可以登记动态失址，observe 可以执行保护和撤销。取锁后不重放请求。503 也可能来自执行或回执故障，不能据此推断操作没有生效。

上表列出目标路由。正式 Controller 先查已认证的 capabilities，再取[兼容等级](../../external-nat-controller/docs/gateway-api.md#兼容性与操作范围)、原生权限和实际保护条件的交集。

| 兼容等级 | 允许的管理请求 |
| --- | --- |
| Full | 五项读取，以及有 Write 权限的 apply 和 resume |
| CleanupOnly | 同样的五项读取，含 POST interfaces、check。写入仍需 Write，只能提交 upsert 为空且 delete 非空的纯删除。禁止混合提交和 resume |
| Unsupported 或兼容性未知 | 仅复查 capabilities，保留未决及清理责任，不允许纯删除 |

P1 的 0.3.4 固定报告 Unsupported。P2 的 0.4.0–0.4.5 同样报告 Unsupported。limits 已分别读取两项额度。从 0.4.1 起，按启用规则枚举单个逻辑接口的 IPv4 组合，支持 DHCP 与手动地址。check 不按存量 mappingId 仲裁，无法读取授权时逐项报告 Unknown。隔离 VM 通过受限测试探针验证子集，不能据此放开正式客户端。兼容等级不解除插件的本地保护职责。

插件首版不主动限流。按[退避范围](../../external-nat-controller/docs/gateway-api.md#错误与退避)，有效 Retry-After 配合 `error.retryScope=Write` 限制 apply（含纯删除）和 resume。All、范围缺失或无法识别时限制全部请求，包括 capabilities。范围本身不指定时长。等待、重读与重算由 Controller 负责，不重放旧请求。参见[仅清理退避](../../external-nat-controller/contracts/gateway/v1/examples/cleanup-backoff.json)和[不兼容复查](../../external-nat-controller/contracts/gateway/v1/examples/unsupported.json)。

## P2 设备侧目标

- **capabilities 与 status**　两者均返回 limits，包含双额度和请求限制。仅 capabilities 返回当前账户的 permissions 和 profiles。后者仅公布[启用规则所覆盖的已验证组合](requirements.md#p2-本地授权规则)，P2 的 multipleExternalEntries 为空数组。status 从持久责任统计 usage，无法核实时对应值为 null。按已知事实报告 health 和 protection，未实现完整保护时 complete 为 false。status 和 observe 不能可靠提供 changeToken 时返回 null，不以 revision 代替。
- **interfaces**　`{}` 枚举获准的接口和族，无映射或无地址也可查，无获准组合时列表为空。过滤条件中任何组合未获准或不存在，统一返回 403 LocalDenied。获准且已配置的组合采集失败仍返回 200，该项为 Unknown。确认无可用地址为 NotReady，有 Available 地址为 Ready。仅披露允许的候选、类别、状态、原因及观察时间。见[接口样例](../../external-nat-controller/contracts/gateway/v1/examples/discovery.json)，只对照已支持的部分。
- **check**　锁内比较 expectedRevision。逐项检查本地授权和支持范围，不占位、不仲裁。每个候选 mappingId 恰好返回一项，不返回请求外 ID，按 ID 关联，顺序任意。授权未知不能当作明确拒绝来排除竞争。见[预检关联](../../external-nat-controller/contracts/gateway/v1/examples/check-association.json)。
- **apply**　仅 Accepted 关联本次新逻辑版本，满足 expectedRevision < mappingVersion ≤ revision。Unchanged、Updated 必须关联已有版本，其余结果只返回请求前已确认的旧版本或 null。见[回执版本规则](../../external-nat-controller/docs/gateway-api.md#apply-回执的逻辑版本)。按[声明操作](design.md#远程批次)支持静态 Create、Update 和按 ID Delete。过期整批未执行返回 409。可表达的逐项拒绝、部分成功及未决结果随 200 返回，每个输入按 ID 关联一项。effects 只列本次已核实的副作用。Accepted 表示持久接纳，实际开放另查。恢复停止项的 Restore 和解除事件的 resume 留给 P4。
- **observe**　分别报告声明、实际尝试的 commit、当前 runtime、偏差和风险。已接纳的静态声明首次因实际额度不足等待时，phase 为 Active，endpoints 为空。已知且可披露的未尝试地址及 CapacityExceeded 列入 waiting，不虚构版本。等待、暂停、停止或规则缺失均不证明清理完成。coverage 与 protection 各自说明完整程度，局部未知保留独立可信事实。

从 0.4.4 起，status 以同一持久快照统计 usage。计入仍有责任的实际尝试，撤净的停止项、已核清失败和零尝试等待只计入逻辑用量。health 保守返回 Unknown，changeToken 为 null，protection.complete 为 false。设备采样不可核实时不把已知 PF 匹配单独当成运行一致，coverage.runtime 标为不完整。详细范围见[隔离复验](p2-validation.md)。

设备在本地核对主调用点、专用 Anchor、设备绑定、实际规则及可见冲突。设备名、内核标志、寿命、PF 标签、原生规则和命令输出留在本机。控制台 JSON 配置与业务 Mapping 的字段各自独立，Controller 不传本地规则或能力设置。

## P3 运行观察

0.5.6 实验范围见 [P3 验证记录](p3-validation.md)，0.4.5 行为见上节。沿用 [v1-d2](../../external-nat-controller/docs/gateway-api.md)，保持 Unsupported。无远程 Retry、回退解除或新阶段。Restore 和 resume 留在 P4。退避次数和原生回退依据留在设备侧。

**变化提示。** status 和 observe 使用同一不透明 changeToken，覆盖已发现的持久状态、运行结果、读取完整性、授权范围内的接口候选、冲突、风险及保护变化。重启后旧标记失效，无法可靠判断时返回 null。标记不替代 revision、完整观察或写前复核。status 不保证刚采样过 PF。

| observe 场景 | 规范化结果 |
| --- | --- |
| [独立修复](../../external-nat-controller/contracts/gateway/v1/examples/separate-repair.json) | 删除 A 的回执只列本批副作用。B 仅缺失时为 Succeeded / Missing，修复成功后为 Succeeded / Match，保留 mappingVersion、endpointVersion 和原 appliedAt。修复失败但已核清且仍仅缺失时沿用原成功历史 |
| [自主重试](../../external-nat-controller/contracts/gateway/v1/examples/autonomous-retry.json) | 已核清的普通失败为 Failed、appliedAt=null，不再列为未决风险。退避不虚构 waiting。重试保留 mappingVersion 和 baseRevision，分配新 endpointVersion，成功后记录新的 appliedAt |
| 成功保存后受限 | 核清为 Stopped 时保留 Succeeded、原版本及成功时间。运行独立报告，撤销未核清时保留 risks。不能从 PF 存在补记成功，也不能从 Missing 推断已清理 |
| 证据不足 | 按已知范围分别报告 commit、runtime、coverage 和 risks，保护完整性单列。无可靠结果的写入按[响应丢失](../../external-nat-controller/contracts/gateway/v1/examples/lost-response.json)重查身份与版本，不重发旧请求 |

P3 仍报告 protection.complete=false。已证实的严重违规按共同契约在 status 和 observe 列出同一 incidents 事件，关联声明删除后仍保留。[事件登记失败](../../external-nat-controller/contracts/gateway/v1/examples/incident-save-failure.json)时立即禁开并安全撤销，phase 保持最后可信阶段，不能提前报告 Stopped。保留可确认的事件 ID 和偏差，status 报 Degraded，observe 报 Gateway 范围 SaveFailed。单纯 XML 自动回退的本地限制不冒充端口或隔离违规，按当前可核实的健康及风险范围报告。

## P4 受管操作

0.6.7 的[验证记录](p4-validation.md#p46-隔离复验)区分来宾和模拟测试。受管操作沿用 [apply 和 resume](../../external-nat-controller/docs/gateway-api.md#apply-和-resume)。仅在五条读取路径均已授权时报告 Read。Write 路径清单包括 apply、resume，apply 支持 Restore。只有 apply、resume 均已授权且未受 user-config-readonly 限制时，capabilities 才可报告 Write。两条动作均须执行写入权限检查。两者均核对 expectedRevision，过期且整批未执行返回 409。原生 ACL、MVC、固定 configd 动作、MappingChannel 请求和回执校验须同时覆盖。resume 单独校验 eventId、outcome 和 protection，不能套用 apply 的 results。

- **Restore** 只对已核清的 Stopped 接纳。网络参数改变报 IdMismatch，不存在报 NotFound，不能借 Restore 修改 metadata。版本校验通过且操作未被保护或执行条件阻断时，对已恢复的相同声明返回 Unchanged 和已有逻辑版本，effects 为空，不重复开放。Deleting 不可恢复。紧急停用或退役期间也禁止 Update。混合批次中独立删除仍优先，不能因某项拒绝回滚已完成清理。
- **回执** 按[版本规则](../../external-nat-controller/docs/gateway-api.md#apply-回执的逻辑版本)和[等待规则](requirements.md#p4-本地安全保护)区分持久接纳与开放。等待时返回 Accepted 及 CapacityExceeded、LinkDown 或 NoAddress，effects 仅列 MappingSaved 和 RevisionAdvanced。容量等待按地址列 waiting，断链或无地址用声明级原因。没有新尝试就不列新 endpoint。仅 Accepted 关联新逻辑版本，接纳不明返回 Unknown 和可确认旧版本或 null。
- **resume** 请求为 `{expectedRevision,eventId}`。成功传输的业务结果在响应体共同字段 apiVersion、revision 之外返回 `{eventId,outcome,protection}`。200 必须回显请求事件 ID，revision 非空且不小于 expectedRevision。仅在独立回读确认版本严格推进、protection.complete=true 且 incidents 不含指定事件时才报 Resolved。未知 ID 或条件不符报 Rejected。提交不明或提交后并发停用使保护无法完整确认时报 Unknown。无法提供合法响应时按共同传输错误处理。响应丢失须重读完整保护，按原 ID 核清，不能把缺失的部分视图当作解除或重发旧请求。
- **观察** status 与 observe 在同一版本和同一保护事实下返回一致的 `{complete,emergencyDisabled,retiring,incidents}`。事件 ID 唯一，每项只公开 eventId、reason、mappingIds。按区分大小写的原字符串去重，无法关联时返回空数组。设备仍逐项保留证据，删除声明后仍可查询事件。限制已经确认时 complete 可为 true。开关不可读返回 null 并置 complete=false。易失停用请求未接续或登记不明时不得报保护完整或 Ready，按实列 PendingOperation 或 SaveFailed。关联偏差归入对应声明，无 ID 的风险用 Gateway 和空 mappingIds。证据不全时分别降低相关 coverage，保留已知偏差、事件及最后可信阶段。

## P4 管理员维护

设备管理接口独立于 Gateway API v1，路径和权限见 [P7 接口表](p7.md#接口方向与代码边界)。管理请求体上限 256 KiB，原有映射与维护通道保留各自限制。以下维护动作使用 HTTPS POST，前缀 `/api/external_nat/maintenance/`。disable 归 Emergency Disable，其余下表动作归 Management Maintenance，两者互不隐含，Controller 均不获授。后端检查原生只读限制和实际路径权限。输入为 JSON，不接受命令片段。

| 路径末段 | admin.php 子命令 | 必填 JSON 与含义 |
| --- | --- | --- |
| disable | emergency-disable | `{}`，明确全局停用，针对最新状态，不要求版本 |
| retry | retry-withdrawals | Web 接受 `{}`，CLI 无参数。只重试已登记撤销，受理不代表撤净 |
| enable | emergency-enable | `{expectedRevision}`，核清后仅解除紧急开关 |
| cleanup | cleanup-orphan | `{expectedRevision,mappingVersion,mapping}`，一次一个，mapping 为原 ID 和全部不可变网络字段，拒绝通配和 metadata |
| retire | retire | `{expectedRevision,confirmRetire:true}`，明确不可逆退役 |

未注册调用点的空库解除紧急停用时，须独立确认 PF 运行且两次读取均无专用锚和调用点。首次退役前须核清设备事件和回退保护，并复核已注册范围。存在阻塞时先核实现场，必要时单独紧急停用。永久退役后不再接受 Resume。详见[生命周期操作](p8c.md)。

维护结果分列当前可确认的 revision、保护状态、是否持久接纳及未决风险。未确认字段用 null，不能把停用请求已发布、限制已保存、规则已撤净混成一次成功。输入错误、版本冲突和权限拒绝分别按 400、409、403 处理。锁忙或执行结果无法表达时报 503，停用标记仍可能生效，先查询再决定后续动作。CLI 失败或仍有风险用非零退出码。通过现有 status、observe 或管理员本地查询核实，不增加业务编辑接口。

确认原生配置自动回退后，管理员 HTTPS 仍由当前原生认证和 ACL 判定，各动作继续核对自身前置。旧凭据风险由管理员隔离核实。解除回退仍只用本地 acknowledge-rollback。Controller 不得调用维护动作，维护接口不接受 Restore、Resume 或释放 VIP 指令。

## P4 兼容资格

[0.7.0 最终实验包](m4a-acceptance.md)的 Full 资格限定为核心产品 `opnsense` 26.7 和 `os-external-nat` 0.7.0，均为 amd64。产品、版本或架构不匹配时为 Unsupported，当前实现返回空 profiles。代码读取产品元数据，不能代替安装前的包摘要核对。版本来源无法核实时读取失败，客户端不得沿用旧资格。仅当已登记 Anchor 且有启用的本地授权规则时列出静态组合。Ready 要求启动核清就绪、当前版本的完整运行提示有效且无已知网关阻塞。未取得有效提示时先按 Unknown 处理，已知故障或禁开时 Degraded。变更后可通过 observe 或独立巡检重新核实。轻量 status 本身不采集 PF。

Full 描述共同协议的可用范围，profiles 只列已实测且当前启用的精确组合。P4 仅考虑 IPv4、TCP、DNAT、Static、单入口。上述实验包按构建和精确平台版本判定。首版按[兼容策略](c7-compatibility.md)独立展示测试覆盖，未测平台版本本身不影响协议兼容结论。运行时单项等待、紧急开关或事件由健康、保护和风险表达，不切换兼容等级。status 在已完成启动核清、保护可信且无网关级阻塞或已知共享故障时才报 Ready。确认故障或禁开报 Degraded，无法判断报 Unknown。P3 原生回退限制仍由设备强制，报告 Degraded，按实列未决风险，不伪造严重事件或开关。

在隔离来宾逐项核实七条 v1 路由、真实 Read/Write 权限（含部分路径授权及原生只读覆盖）、启用组合、额度、健康、变化提示、完整保护、错误与版本关联，覆盖[分阶段验收](p4-validation.md)的恢复和异常反例。以同版共用样例核对，验证候选构建再复查最终 capabilities。未经验证或有阻塞则继续 Unsupported，不能仅凭新增路由、设置 complete 或 P4 结束授予 Full。不新增临时兼容等级。正式联写前仍须按 [M2](../../external-nat-controller/ROADMAP.md#联合验收节点)复核，P4 不代表联写、真实设备或发布资格。

## 联调范围

M1 使用同版[创建删除](../../external-nat-controller/contracts/gateway/v1/examples/create-delete.json)、[本地拒绝](../../external-nat-controller/contracts/gateway/v1/examples/local-denial.json)、[响应丢失](../../external-nat-controller/contracts/gateway/v1/examples/lost-response.json)。请求相对路径拼接上表固定前缀。各场景独立。[本地配置示例](design.md#p2-本地-json-配置)显式授权私网，匹配上述三组及 check-association 的预检前提。允许 m-a 和 m-c，拒绝 m-b。预检拒绝后的直接提交和丢回执后的旧版探针只用于设备对照。

P1 历史实验按 v1-d1 初版 `42d4ef6` 执行，0.3.4 仅支持受限静态 Create、Delete 及相关读取。v1-d2 包含 `7c84fa3` 删除回执勘误。第二次删除已不存在的 ID 仍持久推进版本，核清后返回 Deleted、`mappingVersion: null`，effects 恰含 RevisionAdvanced 和 WithdrawalVerified。旧版检查只断言撤净标记，须补验完整集合。确认清理还要核实原身份、完整观察和风险。
