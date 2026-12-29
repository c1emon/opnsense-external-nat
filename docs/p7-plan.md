# P7 实施与验收计划

[管理界面设计](p7-1.md) · [插件路线图](../ROADMAP.md#p7-管理界面) · [本地回归](../tests/README.md)

P7.1 只确定管理界面的行为和验收条件。[本地工作记录](p7-local.md)覆盖 P7.2～P7.7，[P7.8A](p7-8a-device.md)覆盖默认候选包的原生界面，[P7.8B](p7-8b-device.md)记录实验包与真实 Controller 的联合验收。设计基线为插件 `32f9780`、Controller `9da41ca`。P7 沿用 Gateway API v1-d2、Claim 协作和单网关边界。

## P7.1 设计核对

| 决策 | 当前实现依据 | 后续落实 |
| --- | --- | --- |
| 显式初始化和挂载 | [控制台入口](../net/external-nat/src/opnsense/scripts/external-nat/admin.php)、[注册钩子](../net/external-nat/src/etc/inc/plugins.inc.d/external_nat.inc) | P7.2 区分新装、已有状态、无法核实，单独确认全局加载 |
| 运行参数可配 | [地址历史](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/AddressHistory.php)、[换址复核](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/DynamicFollow.php) | P7.2 调整稳定期、采样连续性和巡检调度 |
| 维护动作 | [维护请求](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingRequest.php) | P7.5 复用四项已有动作，接入撤销重试 |
| 六组原生权限 | [现有 ACL](../net/external-nat/src/opnsense/mvc/app/models/Clemon/ExternalNat/ACL/ACL.xml) | P7.2 建立权限边界，P7.6 用真实账户复验 |
| 整份配置一次提交 | [配置事务](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/MappingMaintenance.php) | P7.2 复用预检、版本保护、撤销和重算 |
| 轻量刷新与手动核实 | [运行观察](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/RuntimeObservation.php)、[状态摘要](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/Snapshot.php) | P7.3 建立映射查询，P7.4 补全运行摘要和时效 |

## P7.2 管理框架、初始化和 Settings

- 先完成菜单、页面路由、原生 ACL 及受限管理调用。用同一有效请求验证允许和拒绝两条路径。无权限、只读账户写入、直接访问未授权 API 均不得产生业务副作用。仅授紧急停用时可直接调用停用 API。加授 View 后可使用页头入口，摘要读取失败不阻断停用。
- 新装走显式建库、名称检查、登记、确认全局加载、核实两个调用点与空清单。覆盖重复初始化、库不可读、同名占用、取消加载、加载结果不明。已登记但未挂载时允许重新核实，不重复建库。全局加载可能同时应用其他待生效规则，确认前说明影响。
- 用包含双栈、Firewall 和共享的整份配置验证 CLI 与页面往返。覆盖双额度初始 0/0、降额保留合法存量、共享依赖拒绝、撤权预检、并发改版及提交后撤销未清。普通保存不触发系统全局加载。
- 默认稳定等待 60 秒、巡检间隔 1 分钟。实现时确定支持范围和单位，校验非法值。现有连续性上限 90 秒按每分钟采样设计。用默认值和较长间隔验证正常采样可达到稳定，漏采、重启或证据失效后重新计时。变更参数时复核既有等待证据和开放前判断，不能凭新间隔补认过去的连续性。事件触发和紧急撤销不能被周期设置阻塞。

## P7.3 Mappings

- 以逻辑声明分页。用一条无入口等待、一条 IPv6 多地址部分成功、一条停止后仍待清理的声明核对列表、筛选、排序和详情。分别显示逻辑版本、逐址版本、提交结果、最近核实和残留风险。检查展示文本转义。
- 用设备替身统计调用。自动刷新和普通翻页不全读 PF、不加载规则、不触发恢复或重算。手动核实正常时不修复或重算，锁内证实严重违规时必须同步交接独立保护。核实失败时仍可辨认历史记录，换版后不能把旧核实结果套给新入口。验证列表 30 秒刷新、暂停、后台停刷和迟到响应。

## P7.4 Status

- 区分候选包 Unsupported、本地未授权、挂载未核实、巡检过期和保护中。验证用量与额度分开计算。用加长的巡检周期验证时效跟随设备采样，刷新失败不更新历史成功时间，缺少可信时间或访问记录时显示未知。无映射关联的暂停事件仍可见。
- 验证 15 秒轻量刷新、关闭自动刷新、手动刷新、切回前台及异常跳转。设备事实缺失或查询失败不得显示为正常、零占用或已撤净。

## P7.5 Maintenance

- 覆盖规则加载锁忙时紧急停用、解除后仍须逐项显式恢复、仅重试已登记撤销、旧版本孤儿清理拒绝、未隔离时取消及退役未交接。分别核对受理、持久保护、运行撤销和未决责任。
- 仅停用权限不得解除或清理。无 Web 回退保护解除入口。维护操作不能代替 Controller 的事件协调、业务恢复、Claim 释放或集群退役。

## P7.6 综合复验

先执行本地回归、管理接口正反例、浏览器交互与布局检查。检查窄屏、长地址、错误定位、未保存草稿和确认弹窗。复核 Gateway API 既有样例与权限边界。每阶段独立审查职责、文件拆分和可维护性，修复后复测并本地提交。

真实环境测试须另获授权。仅在独立临时 OPNsense 环境用浏览器复验原生会话、ACL、全局加载、配置生效、巡检及停用撤销，保留常驻实验室，清理本轮临时资源。记录版本、通过范围和未决项。本地替身不能证明真实 PF、HTTPS 或 ACL 行为。P8B 承接真实 Controller 容量，P8C 承接独立备份与生命周期，正式资格由联合验收确定。

## P7.7 累计复审修正

- 在长巡检周期模拟通知派发失败、进程消费通知后退出、检查中再收通知。对照相同年龄的 Static 和 Dynamic 自动巡检记录。
- 将停用前的页头、配置预检、配置提交、手动核验、维护回复延迟到停用完成后，验证旧确认失效、草稿保留、历史回执可查。
- 复验同一版本挂载已修复或证据缺失时不再触发全局加载。区分配置提交后跳过、实际执行与无法确认的撤销核查。
