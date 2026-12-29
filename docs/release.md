# C7.7 插件发布草稿

插件在本仓独立发布。当前候选源码 1.0.0，已完成[隔离构建与 M5A 限定验收](m5a.md)，仍须核对发布草稿与实测制品，协议 v1-d2。仅接受无前导零的稳定版本 X.Y.Z，主版本至少为 1，不转换 RC、后缀或 pkg revision。M5A 使用带最终版本号的草稿包。

## 一次性准备

- 默认分支合入经审核的发布源码。单独评审 [平台能力与资格](c7-compatibility.md)、正式额度、Makefile 和 pkg-descr。发布脚本不修改版本，不复制实验资格，不授予 Full。[版本一致性测试](../tests/local/bootstrap.php)与[候选资格测试](../tests/local/candidate.php)必须同时通过。换版时保留旧版元数据与不匹配产品的拒绝用例。
- 为 Ubuntu 回归配置仅可读取 c1emon/external-nat-controller 内容的仓库 secret `CONTROLLER_FIXTURES_TOKEN`，确认固定提交 `1eea71cbad3b68a78a43eb40e44ea7ca528e15fd` 可访问。样例用于本地回归，联合验收配对另记。
- `plugin-draft` 环境只允许受保护的默认分支，限制 runner 组只执行本仓审核过的工作流。使用一次性可信 `self-hosted, freebsd, x64, opnsense-plugins` runner，验证其支持 GitHub Actions 的 sh 步骤。构建机须与目标 OPNsense FreeBSD ABI 一致，具备 BSD make、编译工具链、netgraph、PHP、pkg、tar、jq、sha256、gh、zsh。设置 `OPNSENSE_PLUGINS` 为管理员审核并固定的兼容 OPNsense plugins 源码绝对路径，提供 Mk 和 Templates。交互式 zsh 启动脚本须无输出、无跟踪且不覆盖作业令牌。禁止使用业务设备或共享 PR 工作目录。作业结束销毁临时环境。

## 生成与批准

1. 在默认分支手动运行 [Plugin release draft](../.github/workflows/release.yml)，输入插件版本（不带 v）。普通提交不会触发。Ubuntu 在禁网 PHP 容器执行 [现有回归](../tests/README.md)及源码检查。
2. FreeBSD 作业重新获取相同提交，在全新目录执行 [构建脚本](../scripts/release.sh)。核对名称、版本、实验标识及 VerifiedBuild，运行 make check 和 make package。核对包内名称、版本、ABI、说明及资格文件，生成 SHA256SUMS。遇到同名标签或草稿时停止，人工检查既有制品。上传失败可能留下不完整的草稿，禁止直接批准。
3. 仅生成本仓 `vX.Y.Z` 草稿。核对目标提交和附件 `os-external-nat-X.Y.Z.pkg`、`SHA256SUMS`，下载到空目录运行 `sha256sum -c SHA256SUMS`。用同一包完成 [M5A](c7-compatibility.md) 联合验收，补齐实际配对 Controller、部署方式、已测平台、限制及升级回退说明。包或配对变化后重新评估受影响的验收范围。
4. M5A 通过后由发布负责人核对验收记录、摘要、目标提交和标签，人工批准并公开原草稿。公开后重新下载验证摘要。工作流没有公开步骤。草稿和本地回归均不能证明设备或业务验收通过。

## C7.7 本地证据

2026-12-29，禁网 PHP 8.3 CLI 容器通过 106 次本地测试。当时源码对 0.10.0 和 1.0.0 的发布检查分别因版本范围和源码版本不符而拒绝。工作流通过 actionlint（含自定义 runner 标签），脚本通过 sh 语法检查与 ShellCheck。未执行 FreeBSD 正式构建、GitHub Actions、上传或真实设备验证。

## 1.0.0 候选源码检查

2026-12-29，禁网 PHP 8.3 CLI 回归 107 次通过。运行 `sh scripts/release.sh check 1.0.0` 通过，输入 0.10.0 和 1.0.1 均拒绝。候选资格测试直接使用源码 VerifiedBuild，覆盖新库零授权、共享上限、未列出平台和错误产品元数据。五项跨仓测试与本地综合用例也已改用候选资格。仍模拟版本文件、接口和 PF，尚无新 pkg 或实际安装结论。旧版元数据拒绝用例仅验证当前代码，不改变历史实验包行为。
