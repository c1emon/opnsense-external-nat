# OPNsense 的 Gateway API v1 接入

**目标修订 v1-d1 · 2026-12-25**　唯一规范为同级 Controller 仓库的 [Gateway API](../../external-nat-controller/docs/gateway-api.md) 和[共用 JSON 样例](../../external-nat-controller/contracts/gateway/v1/examples/README.md)。按同一修订联调并在发布前固定对应提交。这里仅定义 OPNsense 绑定、权限和本机实现边界。0.3.0 沿用[历史夹具](../contracts/v1/examples/README.md)，不能宣称与新协议兼容。无兼容别名或自动回退。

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

## 能力与诊断

- 设备端按验证通过的补丁、族、模式、协议、地址来源及共享组合公布最终能力和限制。未验证的组合不公布。0.3.4 的静态 IPv4 TCP 私网授权只适合隔离实验，完整兼容和只清理兼容均未验证。
- [地址查询](../../external-nat-controller/contracts/gateway/v1/examples/discovery.json)只披露获准接口和允许的候选。设备名、链路原始信息、标志、寿命及诊断留在插件。[技术设计](design.md#6-设备事件与地址事实)说明如何用本地辅助程序和 ioctl 采集。只读枚举不改变授权或触发开放。
- 设备在本地核对两处主调用点、受管 Anchor、设备绑定、地址、转换与过滤语义及可见冲突，向 Controller 报告统一的 commit、runtime、偏差和风险。原生标签、规则清单和命令输出不进入统一协议。读取不全不等于不存在。
- 设备管理地址范围和能力组合。静态、动态仅区分地址来源。OPNsense 首版均用精确规则。无地址的动态授权也能持久接纳，实际开放还须通过本地核实。执行边界见[正式需求](requirements.md)和[提交设计](design.md#5-提交退出与故障恢复)。

## 联调范围

M1 使用同版[创建删除](../../external-nat-controller/contracts/gateway/v1/examples/create-delete.json)、[本地拒绝](../../external-nat-controller/contracts/gateway/v1/examples/local-denial.json)、[响应丢失](../../external-nat-controller/contracts/gateway/v1/examples/lost-response.json)。请求相对路径拼接上表固定前缀。示例私网需管理员本地授权。正式字段采用 mappingId、mappingVersion 和 endpointVersion，旧预览请求和验证记录只作历史对照。0.3.4 直接使用新请求和响应结构，限静态实验的 Create、Delete 及相关读取。未实现展示字段、Update、Restore、resume、完整保护及主动巡检，compatibility 固定为 Unsupported。
