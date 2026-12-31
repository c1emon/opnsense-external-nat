# 插件构建与发布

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

在仓库根目录运行 `sh tests/verify-dist.sh` 检查附件交接。按[测试说明](../tests/README.md)执行禁网回归，运行 `sh scripts/release.sh check 1.0.1` 核对候选源码及版本。只有兼容 FreeBSD 环境可验证实际构建。原候选和最终草稿验收结果见 [M5A](m5a.md)。
