# OPNsense 的 Gateway API v1 接入

**目标修订 v1-d2 · Controller `57be50b`**　同级仓库的 [Gateway API](../../external-nat-controller/docs/gateway-api.md) 和[共用 JSON 样例](../../external-nat-controller/contracts/gateway/v1/examples/README.md)是唯一协议来源。双方联验和发布记录同一提交。线上仍用 `apiVersion: "v1"`，修订号不参与版本协商或网关 revision。本文说明 OPNsense 绑定及分阶段支持范围。不接受旧草案请求。

## 传输与权限

仅用 OPNsense 原生 HTTPS API、原生 API 用户的 key/secret Basic 认证和 ACL。客户端校验服务端身份，不在重定向时转发凭据。请求和成功响应使用 UTF-8 JSON，GET 无请求体，POST 顶层为对象。路径固定，禁止用户指定命令、PF 文本、设备文件或脚本参数。

**26.7 接入提示。** 对无请求体的 GET 省略 `Content-Type`，可发送 `Accept: application/json`。实测空 GET 携带 `Content-Type: application/json` 会被原生框架按 JSON 语法错误拒绝。带请求体的 GET 还可能在控制器之前收到 HTML 错误或请求流重置。仅对有 JSON 请求体的 POST 设置 JSON 内容类型。见[空 GET 请求头对照](m12-validation.md#复审补验-014)和[非空 GET 前端与动作复验](m12-validation.md#第三轮-013-审查修正复验)。

| 方法和路径 | ACL | 作用 |
| --- | --- | --- |
| GET `/api/external_nat/v1/capabilities` | 读取 | 发现兼容范围、权限和能力组合 |
| GET `/api/external_nat/v1/status` | 读取 | 轻量查看变化、健康、限制和事件 |
| POST `/api/external_nat/v1/interfaces` | 读取 | 枚举授权接口的 IP 或按逻辑接口及族过滤 |
| GET `/api/external_nat/v1/observe` | 读取 | 获取逻辑声明、规范化实际结果、保护和风险 |
| POST `/api/external_nat/v1/check` | 读取 | 同一版本下逐项预检本地授权 |
| POST `/api/external_nat/v1/apply` | 受管写入 | 显式增量变更 |
| POST `/api/external_nat/v1/resume` | 受管写入 | 协调解除指定严重违规事件 |

原生 ACL 分离 Read、Write 和 Settings，Controller 只获前两项。Controller 不得直接操作 configd、修改设置或调用管理员强制清理。读请求不携带修复命令。原生认证、ACL 和传输层可能提前终止而无 JSON，不能据此确定是否提交。兼容、错误、退避及重查均按[共同规则](../../external-nat-controller/docs/gateway-api.md#错误与退避)。

## 兼容等级与退避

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

## 联调范围

M1 使用同版[创建删除](../../external-nat-controller/contracts/gateway/v1/examples/create-delete.json)、[本地拒绝](../../external-nat-controller/contracts/gateway/v1/examples/local-denial.json)、[响应丢失](../../external-nat-controller/contracts/gateway/v1/examples/lost-response.json)。请求相对路径拼接上表固定前缀。各场景独立。[本地配置示例](design.md#p2-本地-json-配置)显式授权私网，匹配上述三组及 check-association 的预检前提。允许 m-a 和 m-c，拒绝 m-b。预检拒绝后的直接提交和丢回执后的旧版探针只用于设备对照。

P1 历史实验按 v1-d1 初版 `42d4ef6` 执行，0.3.4 仅支持受限静态 Create、Delete 及相关读取。v1-d2 包含 `7c84fa3` 删除回执勘误。第二次删除已不存在的 ID 仍持久推进版本，核清后返回 Deleted、`mappingVersion: null`，effects 恰含 RevisionAdvanced 和 WithdrawalVerified。旧版检查只断言撤净标记，须补验完整集合。确认清理还要核实原身份、完整观察和风险。
