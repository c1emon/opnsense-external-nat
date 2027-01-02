# 插件构建与发布

## 1.0.2 正式发布

2027-01-02，[插件 1.0.2](https://github.com/c1emon/opnsense-external-nat/releases/tag/v1.0.2) 从 [Actions 53267939168](https://github.com/c1emon/opnsense-external-nat/actions/runs/53267939168) 生成的第二轮草稿 **507368684** 正式发布。标签 `v1.0.2` 指向 `bb84610b3259721d46b71f684c665cd2f1e9ef32`，包含 `a5048ab` 的[巡检取锁等待及分阶段诊断](design.md#写入顺序与锁)。配对 [Controller 1.1.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.1.0)。

公开后已核对远程标签、正式发布状态和发行说明。匿名下载的[安装包](https://github.com/c1emon/opnsense-external-nat/releases/download/v1.0.2/os-external-nat-1.0.2.pkg)与[校验清单](https://github.com/c1emon/opnsense-external-nat/releases/download/v1.0.2/SHA256SUMS)均与第二轮验收附件逐字节一致，`verify-dist.sh` 复验通过。两份摘要、带业务升级与联测结果见 [M5A 定向验收](m5a.md#102-草稿定向验收)。

**第二轮 R4 定向验收有保留通过。** 巡检争锁专项、升级、重启恢复和撤单通过。30 分钟联测未重现巡检延期。重载时短暂的 503 和 Controller 同步告警已纳入[发布判断](m5a.md#发布判断)与[英文发行说明](release-notes.md)。[首轮构建](https://github.com/c1emon/opnsense-external-nat/actions/runs/53239402255) 的同名草稿 507178871 已删除，其验收记录和摘要仅对应 `5249a0e`。

- **版本与资格。** Makefile 与 [VerifiedBuild](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/VerifiedBuild.php) 同步为 1.0.2。[能力矩阵](c7-compatibility.md#102-构建资格)、初始额度和 pkg-descr 的功能范围沿用 1.0.1。保持 Gateway API v1、SQLite v11 和系统 pfctl。
- **行为变化。** 指定查询仅在明确锁竞争时[有限等待](design.md#写入顺序与锁)，并改善[本机诊断](p8c.md#本机状态与故障判断)。校验配置回退交接标记，保留已登记撤销和紧急停用路径。现场查询失败的具体原因尚未证实。
- **升级边界。** 从 1.0.1 升级无需迁移数据或重新登记 Anchor。按[同格式升级](p8c.md#同格式升级)隔离写入者、分别备份原生配置和 SQLite，恢复写入前核验逻辑状态、规则、各端点与新流。生产升级另行安排。

### 本地回归记录

首轮基于插件 `9e9a94f` 及 1.0.2 版本和夹具调整。加入巡检修复后再次运行禁网 PHP 回归，115 次通过，P8C 和 P8A.1 的 `trace 0 8 dynamic` 通过。下表保留首轮本地结果，设备结论见 [M5A](m5a.md#102-草稿定向验收)。

| 检查 | 结果 |
| --- | --- |
| 版本和交付脚本 | `release.sh check 1.0.2` 通过，错误输入 1.0.1 被拒绝。`tests/verify-dist.sh` 用模拟附件通过正反例 |
| 插件 | 禁网 PHP 8.3、临时 SQLite 的 114 次本地回归通过。P8C 安装路径下的 CLI、查询诊断及备份恢复检查通过，测试库摘要不变 |
| 管理页面 | 本地 Chrome 和模拟响应的 50 项测试通过 |
| Gateway v1 | Controller 标签 `v1.1.0`（`e136c76`）的 `go test -mod=readonly -count=1 ./internal/gateway/...` 通过 |
| 跨仓 | 同一 Controller 标签、LB `v0.4.0` 的 Claim 配置、本机 envtest 1.37.0 及禁网 [PHP 桥接](../tests/support/dual-wire.php)。双栈、IPv6 Firewall、改绑、Dynamic、共享多入口和 Resume 共 6 项通过 |

联测使用标签源码临时副本和候选插件的实际 PHP 代码。设备元数据、接口和 PF 使用替身，未调用真实网关。版本资格的 Full 结果不能代替 FreeBSD 构建、实机升级或业务验收。

## 1.0.1 正式发布

2026-12-31，[插件 1.0.1](https://github.com/c1emon/opnsense-external-nat/releases/tag/v1.0.1) 从已验收草稿 504882400 正式发布，标签指向 `29d003aa07a76638a66e257fb40aca8610ce737b`。配对 [Controller 1.1.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.1.0)，沿用 Gateway API v1、SQLite v11 和系统 pfctl。[定向补验及制品摘要](m5a.md#101-草稿定向补验)记录了升级、重载、独立租约、直接冲突、Claim 交接和临时控制面停止超时。业务场景限定通过。公开后匿名下载的[安装包](https://github.com/c1emon/opnsense-external-nat/releases/download/v1.0.1/os-external-nat-1.0.1.pkg)和[校验清单](https://github.com/c1emon/opnsense-external-nat/releases/download/v1.0.1/SHA256SUMS)与验收附件逐字节一致。另见[构建资格](c7-compatibility.md)与[升级风险](p8c.md)。

## 发布历史

2026-12-30，[插件 1.0.0](https://github.com/c1emon/opnsense-external-nat/releases/tag/v1.0.0) 正式发布，配对 [Controller 1.0.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.0.0)，使用 Gateway API v1-d2。公开下载的插件包和 SHA256SUMS 与 [M5A 定向补验](m5a.md)制品一致。

[Gateway API v1](api.md) 已定版。Controller 单独升级时可继续配对现有插件包，按实际提交与包摘要核验兼容性。插件在本仓独立发布。仅接受无前导零的稳定版本 X.Y.Z，主版本至少为 1，不转换 RC、后缀或 pkg revision。M5A 使用带最终版本号的草稿包。

## 一次性准备

- 默认分支合入经审核的发布源码。单独评审 [平台能力与资格](c7-compatibility.md)、正式额度、Makefile 和 pkg-descr。发布脚本不修改版本，不复制实验资格，不授予 Full。[版本一致性测试](../tests/local/bootstrap.php)与[候选资格测试](../tests/local/candidate.php)必须同时通过。换版时保留旧版元数据与不匹配产品的拒绝用例。
- 在 GitHub 托管的 Ubuntu Runner 上启用 Actions。公开仓库按提交检出，使用默认只读权限，无需自托管 Runner 或跨仓令牌。工作流固定读取 Controller `1eea71c` 的样例，其 JSON 与 [v1 定版提交](api.md) 一致。发布时分别记录契约提交和实际联合验收配对，勿将样例来源当作已测 Controller 版本。
- 为 `plugin-draft` 环境设置受保护的默认分支限制。只有独立草稿作业需要 `contents: write`。创建草稿的步骤通过交互式 zsh 使用本次作业的内置令牌。工作流没有公开发布步骤。

## 生成与批准

1. 从默认分支手动运行 [Plugin release draft](../.github/workflows/release.yml)，输入不带 v 的稳定版本号。普通提交不会触发。Ubuntu 先运行[附件检查测试](../tests/verify-dist.sh)和禁网 PHP 8.3 [回归](../tests/README.md)，核对源码版本与构建资格。
2. 第二台 Ubuntu Runner 检出相同源码及 [OPNsense plugins 26.7 的 Mk 和 Templates](https://github.com/opnsense/plugins/tree/79dbe8caaa0445850861a360923566638a10ec7f)。通过 [FreeBSD VM Action v1.6.2](https://github.com/vmactions/freebsd-vm/tree/6039daf7922cbb2e6f15e364505b13e777a06c45) 启动临时 FreeBSD 15.1 amd64 来宾，安装 jq、PHP 8.5 及 SQLite3 扩展。来宾用 `OPNSENSE_PLUGINS` 指向检出的依赖，运行[构建脚本](../scripts/release.sh)和包清单检查。Action 和构建规则固定到完整提交，来宾补丁和 pkg 仓库依赖可能随时间变化。
3. 构建作业核验回传的包和 SHA256SUMS，将清单摘要写入作业摘要，再把两个文件作为同一份 Actions artifact 传递。独立草稿作业在新环境下载附件，用原始源码里的[校验脚本](../scripts/verify-dist.sh)对照该摘要复核。额外文件、摘要不符、同名标签或草稿均须停止。上传失败时人工检查残留草稿。
4. 仅生成本仓 `vX.Y.Z` 草稿。核对目标提交和附件 `os-external-nat-X.Y.Z.pkg`、`SHA256SUMS`，下载到空目录，使用本次构建的清单摘要执行 `sh scripts/verify-dist.sh "$VERSION" "$DOWNLOAD_DIR" "$CHECKSUM"`。用同一包完成 [M5A](m5a.md) 联合验收，补齐实际配对 Controller、部署方式、已测平台、限制及升级回退说明。包或配对变化后重新评估受影响的验收范围。
5. M5A 通过后由发布负责人核对验收记录、摘要、目标提交和标签。确认[英文发行说明](release-notes.md)中的占位内容已全部替换，移除 Pending M5A 提示，人工批准并公开原草稿。公开后重新下载验证摘要。工作流没有公开步骤。草稿和本地回归均不能证明设备或业务验收通过。

## 本地检查范围

在仓库根目录运行 `sh tests/verify-dist.sh` 检查附件交接。按[测试说明](../tests/README.md)执行禁网回归，运行 `sh scripts/release.sh check 1.0.2` 核对候选源码及版本。只有兼容 FreeBSD 环境可验证实际构建。历史发行包验收结果见 [M5A](m5a.md)。
