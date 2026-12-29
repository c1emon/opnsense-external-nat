# External NAT for OPNsense

【平台】未列入[隔离测试范围](docs/c7-compatibility.md)的版本会在 Status 页面提示，运维人员自行评估。设备能力和构建资格单独核实。

**交付**　从独立 pkg 部署请按[首次安装](docs/p8c.md#首次安装)操作。[插件制品与发布草稿](docs/release.md)说明正式候选前置条件、FreeBSD 构建和人工批准流程。

**生命周期**　[P8C 本机管理流程](docs/p8c.md)覆盖独立备份、同格式升级比对、隔离恢复准备、退役解绑和卸载前本机检查。[隔离设备复验](docs/p8c-device.md)限定通过，候选交接见 [M5A](docs/m5a.md)。

**验收状态**　[M4A 单网关隔离验收](docs/m4a-acceptance.md)限定通过。[1.0.0 候选](docs/c7-compatibility.md)已在隔离设备构建并通过 [M5A 最低方案](docs/m5a.md)限定验收。后续修复尚未重新打包实测，未发布。

**性能验证**　[P8A 性能优化与回归](docs/p8a6.md#6f-性能评估与收尾)已完成。[隔离设备测量](docs/p8a6-device.md)覆盖 IPv4 TCP DNAT 最多 508 个静态入口。首版沿用 [P8B](docs/p8b-device.md) 请求限制，额度默认 0/0，实验峰值不作为生产容量。

**开发分支**　[M4A.5](docs/m4a5.md) 已完成动态发现与自主跟随的本地及跨仓验证。[5g-R5](docs/m4a5-r5.md) 已验证 PPPoE 同址重拨自主恢复和重载协调。结合[第二轮记录](docs/m4a5-retest.md)，5g 在隔离固定后端范围通过。快速换址撤旧前的两条旧 IPv4 新流到达原固定后端，按现行判据不再单独阻断。当时默认设备资格保持关闭，[5h 正式 LB 联测](docs/m4a5-h.md)通过，未发布新包。P7.2 起只使用新建的 SQLite v11 库，拒绝其他格式，不自动迁移或重建。

**首版目标**　1.0.0 按[兼容策略](docs/c7-compatibility.md)标明已测环境。未测平台版本仅提示，实际能力和本地授权仍须核实。

**历史静态共享基线**　[0.10.0 候选版](docs/m4a4.md)已实现静态 DNAT 多地址、多端口、双额度和按入口独立撤销。共享默认关闭。候选版报告 `Unsupported`，`profiles` 为空，本地配置不能授予设备资格。[4h 固定设备和 4i 正式 LB 联测](docs/m4a4-device.md)使用同版本的独立实验包，已验证 IPv4 TCP 静态 DNAT 共享和独立 UDP 恢复。

**已验证的 IPv6 直连基线**　[0.9.0 最终实验包](docs/m4a3-device.md)通过隔离来宾与正式 LB v0.4.0 联测。限定 OPNsense 26.7 CE amd64，按本地授权公布四项静态单入口 DNAT 和两项 [IPv6 Firewall 直连](docs/m4a3.md)。同版候选报告 `Unsupported`，profiles 为空。仅用于实验。

**已验证的双栈基线**　P5 的 [0.8.1 最终实验包](docs/m4a2-device.md)在 OPNsense 26.7 CE amd64 隔离来宾报告 `Full`，按本地授权公布 IPv4、IPv6 各自的静态 TCP、UDP 单入口 DNAT。相同版本的候选包为 `Unsupported`，profiles 为空。见[地址资格与恢复](docs/design.md#p5-双栈静态入口)。

**已验证的 IPv4 基线**　[0.7.0 最终实验包](docs/m4a1-device.md)在 OPNsense 26.7 CE amd64 隔离来宾报告 `Full`，按本地授权公布静态 IPv4 单入口 DNAT 的 TCP、UDP 组合。保留 SQLite v7 和原 TCP 标签。

**历史构建**　[0.6.7 最终实验包](docs/p4-validation.md#p46-隔离复验)在 OPNsense 26.7 CE amd64 隔离来宾通过静态组合验证，报告 Gateway API v1-d2 的 `Full`。同版本候选包仍报告 `Unsupported`，请按验证记录中的包摘要区分。[M2 静态 IPv4 隔离联验](tests/m2/README.md)已通过。[M3 单网关恢复与同址交接](docs/m3-device.md)通过 IPv4 TCP 隔离联测。未做物理设备验收，不用于生产。

**使用边界**　Controller 仅使用 Read 和 Write。管理员通过本地命令或独立 Maintenance 权限执行紧急停用、解除、逐项孤儿清理及不可逆退役。解除网关限制不重开已停止映射。见[保护需求](docs/requirements.md#p4-本地安全保护)、[执行顺序](docs/design.md#p4-保护与恢复)、[接口和权限](docs/api.md#p4-受管操作)、[隔离复验](tests/p4/README.md)及[路线图](ROADMAP.md)。

**首版分工**　插件在本地授权内管理地址、实际入口、专用 PF Anchor 和恢复。Controller 管理业务授权、目标、逻辑占用、VIP 保护和停止后的显式恢复。

## P2 设计入口

- [本地授权规则和双额度](docs/requirements.md#p2-本地授权规则)说明如何授权、判断冲突、撤权和保留声明。
- [JSON 配置与管理命令](docs/design.md#p2-本地-json-配置)说明如何选择一个入口接口、整体提交配置、查看状态和重试撤销。下述旧实验命令只对应各自版本。
- [静态接口核实](docs/design.md#p2-静态接口核实)覆盖主地址、附加地址和 DHCP 获取的 IPv4。Static 始终绑定指定 IP，不设稳定期。P2 每个内部端点只允许一个入口。P5 的[共享配置与收缩步骤](docs/m4a4.md#4d-共享配置与资格)另列。
- [协议与联调边界](docs/api.md#兼容等级与退避)区分设备探针、Controller 接入和联合验收。

## P1 实验记录

旧预览需求和 API 基线为 `d728f9d`，开发前设计基线为 `756e30d`。M1.2 已在隔离的 OPNsense 26.7 CE Nano amd64 上复验 0.1.4 实验包。根据配置并发与自动回退实验，插件权威业务状态统一使用本地 SQLite，日常只读 `config.xml`。正常重启保留有限自主恢复的设计，历史数据库和整机快照须由管理员先隔离再恢复。详见[实验记录](docs/m12-validation.md)和[复验步骤](tests/m12/README.md)。

M1.3 的 0.2.3 实验包使用随包安装的只读辅助程序，以 JSON 交付双栈运行接口事实，取消了对 ifconfig 的依赖。详见[隔离验证](docs/m13-validation.md)与[复验步骤](tests/m13/README.md)。HTTPS 提供 Settings 查看、capabilities、status 和 interfaces。首次建库、选择挂载、验空及授权 WAN 读取仅限本地管理员通过控制台显式执行。默认不挂载 Anchor，不声明完整 v1 或仅清理兼容性，不支持映射写入。尚未发布或验证其他补丁版本。

M1.4 的 0.3.4 实验包按 v1-d1 初版 `42d4ef6` 实现静态 IPv4 TCP DNAT 的 check、apply 和 observe。默认无授权，只有控制台明确配置的私网地址及端口对可以进入实验。专用 Write 权限与 Read、Settings 分离。已在本地隔离 VM 复验，详见[验证记录](docs/m14-validation.md)和[复验步骤](tests/m14/README.md)。仅支持全新 SQLite 结构，不迁移旧库或接受旧请求。完整 v1、仅清理兼容性和动态地址能力仍未声明。不得接入真实网关。

## 首版文档

- [P7 管理界面设计](docs/p7-1.md)和[分阶段验收计划](docs/p7-plan.md)说明管理界面与权限。[P7 本地进度](docs/p7-local.md)与已发布或实机核实的范围分开记录。
- [正式需求](docs/requirements.md)规定授权、入口生命周期、本地保护及 M1 验收边界。
- [OPNsense 接入](docs/api.md)规定原生 HTTPS 路径、权限和诊断边界。
- [统一 Gateway API v1-d2](../external-nat-controller/docs/gateway-api.md) 和[共用样例](../external-nat-controller/contracts/gateway/v1/examples/README.md)由同级 Controller 仓库维护。插件内[原 JSON](contracts/v1/examples/README.md)仅用于旧实验复验。
- [技术设计](docs/design.md)说明原生插件集成、写入协调、PF 核对和异常恢复。
- [开发路线图](ROADMAP.md)列出各阶段交付条件、隔离 VM 拓扑和验证顺序。

## 项目约定

| 项目 | 名称 |
| --- | --- |
| 插件源码目录 | `net/external-nat/` |
| 展示名称 | External NAT |
| `PLUGIN_NAME` | `external-nat` |
| 安装包 | `os-external-nat` |
| MVC 模块 | `Clemon/ExternalNat` |
| configd、脚本及数据目录名 | `external-nat` |
| 辅助程序 | `external-nat-ifprobe` |
| 操作锁 | `/var/run/external-nat.lock` |
| API 和 UI | `/api/external_nat/`、`/ui/external_nat` |
| ACL | `page-external-nat-read`、`page-external-nat-write`、`page-external-nat-view`、`page-external-nat-policy`、`page-external-nat-emergency`、`page-external-nat-operations` |
| 防火墙钩子 | `external_nat.inc`、`external_nat_firewall` |
| PF Anchor（0.2.2 起） | `external-nat` |

**0.2.3 是命名不兼容的实验包。** 仅用于全新隔离环境，旧预览包不支持原地升级。没有旧路由、权限、命令或数据库兼容层，不自动迁移、删除或重建旧状态。旧实验实例由管理员隔离处理。请按[复验步骤](tests/m13/README.md)显式初始化并重新授权。

## Controller 基线与研究记录

与 `external-nat-controller` 平级检出时，可从以下文档了解接入契约及已有实验。首版两端联合发布，各自独立安装。

- `../external-nat-controller/docs/opnsense-plugin-draft.md` 保留早期插件草案，当前插件需求见本仓库正式需求。
- `../external-nat-controller/docs/opnsense.md` 定义 Controller 的正式接入契约。
- [Controller 路线图](../external-nat-controller/ROADMAP.md)列出独立开发阶段和联合验收节点。
- `../external-nat-controller/docs/opnsense-firewall-hooks.md` 记录专用 Anchor 原型的实验结果和限制。
