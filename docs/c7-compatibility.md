# 平台测试范围与设备能力

首版插件和 Controller 均为 1.0.0。两仓独立发布，发行说明列出实际配对及测试环境。[Gateway API v1](api.md) 已定版，线上行为沿用首版的 v1-d2 基线。C7.1 确定策略，C7.8 完成本地实现与复审。

## 当前实现与变更

[DeviceCapabilities](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/DeviceCapabilities.php) 读取产品标识、架构及版本。full 校验产品身份、架构、必要元数据和插件 VerifiedBuild 资格，平台版本不再参与等值准入。profiles、Dynamic 和共享沿用相同资格检查与各自的本地约束。0.10.0 为历史实验版本。当前构建资格见下表。

管理只读接口 management/status 的 platformBaseline 描述历史隔离环境。platformCoverage 取 baseline（版本与基线相同）、unlisted（版本未列入）、incompatible（产品或架构不匹配）或 unavailable（元数据读取失败）。baseline 不证明当前发行包、设备型号或安装环境已经通过测试。unavailable 时不沿用旧版本或资格，版本与兼容等级为空，profiles 及设备组合清空，仍可查看独立保护和维护信息。

| 情况 | 管理界面 | 设备行为 |
| --- | --- | --- |
| 在该插件发行版的已测环境内 | 标出实际版本和测试范围 | 仍按协议、构建和设备实况判定 |
| 可识别的 OPNsense，版本未列入已测范围 | 明示未测试、列出已测版本，提示运维人员自行评估 | 允许安装使用，不因版本号单独拒绝、降级或要求确认 |
| 产品身份或必要元数据无法核实，构建或架构不兼容 | 分别说明读取故障或不兼容 | 不沿用旧资格，不靠提示放行 |
| 实际能力缺失、授权不足、保护未核清 | 显示受影响能力和恢复建议 | 按现有契约限制相关操作，保留待清理责任 |

管理只读接口独立传递测试覆盖信息，Status 页面刷新时更新。Gateway API 不新增测试标志，不改变 Full、Unsupported、健康、profiles 和本地授权的含义。平台版本变化仍应刷新设备事实。同一次规划中，Static、Direct 与 Dynamic 共用本次读取的构建资格。重新规划、接纳和加载前后各自重新取证，禁止跨决策缓存。Create、显式 Restore、等待后首次开放和加载核验均须核实对应 profile，包含不共享的 Static 和 Direct。缺少资格时不得新增或恢复新版本。已经成功的独立静态项仍可在本地授权、保护和现场核验均通过时修复同一版本。共享和动态项仍须满足各自资格。失去资格不妨碍独立核实与安全撤权。保留原生加载协调、Anchor 登记和读回、接口地址资格、双额度、组合授权与失败保护。禁止从实验包直接复制全量资格。Controller 在 Unsupported 或兼容性未知时仅复查 capabilities，插件继续承担本地保护。

## 1.0.2 构建资格

正式源码的 `VerifiedBuild::FULL_VERSION` 只匹配 1.0.2。核心产品 opnsense 与插件 os-external-nat 都须为 amd64，元数据可核实。用本版代码读取 1.0.1、1.0.3 或不匹配的产品元数据时，必须返回 Unsupported 和空 profiles。

相对 1.0.1，取锁等待、查询诊断和回退交接校验没有改变授权、地址选择、PF 规则生成或共享许可。复核后沿用下表的 10 个基础组合和 3 项共享上限，以及首次安装的零额度、空授权和未注册状态。平台基线仍为 OPNsense 26.7 CE Nano amd64。Full 表示协议兼容等级。正式包沿用第二轮验收制品。安装、升级与联测范围见 [M5A 定向验收](m5a.md#102-草稿定向验收)，不外推到生产补丁版。

## 1.0.1 构建资格

本次仅调整独立 Anchor 共存及根名称清单完整性检查。复核后沿用 1.0.0 的组合、共享上限、初始零额度及平台基线。构建资格只认本包的精确版本。旧版验收记录仅适用于原制品。

1.0.1 与 Controller 1.1.0 的定向 [M5A](m5a.md#101-草稿定向补验) 业务场景限定通过，正式发布沿用同一包。

## 能力矩阵

[构建资格](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/VerifiedBuild.php)按两仓 [M4A 最终矩阵](m4a-acceptance.md#资格矩阵)逐项设置。下表每行含 TCP 和 UDP 两个基本组合，列出的共享是本地可授权的上限。

| 来源 | 模式 | 可授权的同目标共享 |
| --- | --- | --- |
| IPv4 Static | DNAT | TCP 可用 Addresses、Ports 和 Combined。UDP 无 |
| IPv6 Static | DNAT | 无 |
| IPv6 Direct | Firewall | 无 |
| IPv4 Dynamic | DNAT | 无。每条声明仍须独立判定唯一合规地址 |
| IPv6 Dynamic | DNAT | TCP 和 UDP 各自仅 Addresses |

IPv4 Static TCP 的 Combined 资格涵盖两种纯组合。本地只授权 Addresses 和 Ports 时不允许混合。早期 IPv4 Dynamic TCP Ports 实验未纳入最终矩阵，本版不启用。

首次初始化未登记 Anchor、未授权、共享为空、两项额度为零，profiles 为空。已存在的 SQLite v11 会保留本地配置和责任，安装前须核实旧授权、实际设备与在途操作。切勿将旧实验库直接当作已验收配置。升级前按[同格式升级](p8c.md#同格式升级)核验备份与设备状态。

## 验收与交付

1. 本地用相同能力分别输入已测与未列出的版本，检查除版本事实及测试提示外，兼容等级、profiles 和操作许可一致。对未列出版本叠加错误产品、缺失元数据或未注册 Anchor，确认真实限制仍在。验证动态跟随、共享、撤权和重启后提示一致。
2. [Web GUI](p7.md)、[HTTPS](p8b-device.md) 和[生命周期](p8c.md) 为 OPNsense 26.7 CE Nano amd64 隔离实验记录。仅说明各自的包及路径。P8C 为同版本换包，未验证跨版本升级。未测版本的模拟样例不增加已测平台清单。
3. M5A 使用最终候选 pkg 验证安装、原生加载、管理页面、业务能力、备份隔离恢复、退役及卸载，与 Controller 两种部署联合验收。正式包在兼容 FreeBSD 环境构建，插件仓生成含 SHA256 的 GitHub Release 草稿，人工批准后发布。发布后维护 SQLite 升级路径。

## 本地验证边界

[本地回归](../tests/README.md)模拟版本变化、产品或架构不匹配、元数据不可用、共享与动态入口变化，核实提示、资格和保护相互独立。设备与 PF 使用替身，结果不扩展已测平台清单。真实候选的范围见 [M5A](m5a.md)。
