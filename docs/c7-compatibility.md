# 平台测试范围与设备能力

首版插件和 Controller 均以 1.0.0 为目标。两仓可单独发补丁，发行说明列出实际配对及测试环境。协议仍为 v1-d2。C7.1 确定策略，C7.8 完成本地实现与复审。

## 当前实现与变更

[DeviceCapabilities](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/DeviceCapabilities.php) 读取产品标识、架构及版本。full 校验产品身份、架构、必要元数据和插件 VerifiedBuild 资格，平台版本不再参与等值准入。profiles、Dynamic 和共享沿用相同资格检查与各自的本地约束。默认 0.10.0 候选包仍为 Unsupported。

管理只读接口 management/status 的 platformBaseline 描述历史隔离环境。platformCoverage 取 baseline（版本与基线相同）、unlisted（版本未列入）、incompatible（产品或架构不匹配）或 unavailable（元数据读取失败）。baseline 不证明当前发行包、设备型号或安装环境已经通过测试。unavailable 时不沿用旧版本或资格，版本与兼容等级为空，profiles 及设备组合清空，仍可查看独立保护和维护信息。

| 情况 | 管理界面 | 设备行为 |
| --- | --- | --- |
| 在该插件发行版的已测环境内 | 标出实际版本和测试范围 | 仍按协议、构建和设备实况判定 |
| 可识别的 OPNsense，版本未列入已测范围 | 明示未测试、列出已测版本，提示运维人员自行评估 | 允许安装使用，不因版本号单独拒绝、降级或要求确认 |
| 产品身份或必要元数据无法核实，构建或架构不兼容 | 分别说明读取故障或不兼容 | 不沿用旧资格，不靠提示放行 |
| 实际能力缺失、授权不足、保护未核清 | 显示受影响能力和恢复建议 | 按现有契约限制相关操作，保留待清理责任 |

管理只读接口独立传递测试覆盖信息，Status 页面刷新时更新。Gateway API 不新增测试标志，不改变 Full、Unsupported、健康、profiles 和本地授权的含义。平台版本变化仍应刷新设备事实。准入、实际提交、自主恢复使用一致判据。保留原生加载协调、Anchor 登记和读回、接口地址资格、双额度、组合授权与失败保护。禁止从实验包直接复制全量资格。Controller 在 Unsupported 或兼容性未知时仅复查 capabilities，插件继续承担本地保护。

## 验收与交付

1. 本地用相同能力分别输入已测与未列出的版本，检查除版本事实及测试提示外，兼容等级、profiles 和操作许可一致。对未列出版本叠加错误产品、缺失元数据或未注册 Anchor，确认真实限制仍在。验证动态跟随、共享、撤权和重启后提示一致。
2. [Web GUI](p7-8b-device.md)、[HTTPS](p8b-device.md) 和[生命周期](p8c-device.md) 为 OPNsense 26.7 CE Nano amd64 隔离实验记录。仅说明各自的包及路径。P8C 为同版本换包，未验证跨版本升级。未测版本的模拟样例不增加已测平台清单。
3. M5A 使用最终候选 pkg 验证安装、原生加载、管理页面、业务能力、备份隔离恢复、退役及卸载，与 Controller 两种部署联合验收。正式包在兼容 FreeBSD 环境构建，插件仓生成含 SHA256 的 GitHub Release 草稿，人工批准后发布。发布后维护 SQLite 升级路径。

## C7.8 本地结果

2026-12-29，禁网 PHP 8.3 CLI 通过 106 次运行，模拟浏览器通过 47 项测试。覆盖已测版本切换到模拟未测版本、共享修复、动态地址变化、重启与撤权、错误身份或架构、无法读取元数据、Anchor 未登记和 Status 连续刷新。五项 Controller 跨仓用例通过。使用测试替身提供合格构建与模拟 PF，未改变真实资格常量、SQLite v11 或 v1-d2。未构建正式 pkg，未进行新实机验证。
