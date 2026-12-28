# P4 隔离复验

只在一次性无网络 root 测试容器和[隔离来宾](../p3/README.md)执行。设置 ENAT_EXAMPLES 指向同版 Controller 的 contracts/gateway/v1/examples，来宾随只读介质传入。容器从仓库根目录执行以下命令。

```sh
set -e
for t in tests/p21/policy.php tests/p2/unit*.php tests/p3/con*.php tests/p3/[ijr]*.php tests/p4/unit*.php; do
    php "$t"
done
php tests/p4/unit46.php --partial
```

各阶段从独立、未安装过插件的 OPNsense 26.7 CE Nano amd64 实例开始。P4.5 允许在零声明、事件已清、未退役且已验空的同一来宾上按 lab45、lab44、lab43 顺序复验，历史恢复放在最后。按 [P2](../p2/README.md) 构建安装对应阶段包，全新 SQLite v7，明确启用挂载并手工重载验空，先运行一次 inspect.php。vtnet1 使用 52:54:00:00:77:01，添加 10.40.0.2/24、10.40.0.3/32 两个实验别名。设置 ENAT_DISPOSABLE_LAB=1。脚本会主动改写来宾规则、写入保护记录和清除实验声明，结束后用 admin.php inspect-anchors 验空并销毁实例。

## P4.1

运行 php tests/p4/lab41.php。重启后使用 admin.php status 对照两个事件和零占用，再次验空。P3 的 lab36 仅用于原版本，其无 ID 完整违规规则对在 P4 会阻断后续恢复。

## P4.2

运行 php tests/p4/lab42.php。脚本通过工作锁暂缓巡检，验证停用调用者退出后的接续。重启后对照 admin.php status 的 retiring、usage 和 inspection，并再次验空。

## P4.3

按 [P2 HTTPS](../p2/README.md#https) 在来宾准备仅 root 可读、退出即回收的一次性账户辅助文件。除 read 和 write 外，maintenance 仅 Maintenance、settings 仅 Settings、limited 同时具备 Read、Write、Maintenance、user-config-readonly。先核实本地 WebGUI 证书与来宾身份。运行 php tests/p4/lab43.php。期间会主动回写隔离实例的旧库，务必在实验开始前隔离所有业务网络和其他写入方。

## P4.4

按 P4.3 的 HTTPS 准备运行 php tests/p4/lab44.php。脚本会移除和恢复实验别名，登记并协调解除独立事件。核对原生巡检返回后的 SQLite 和 PF。

## P4.5

按 P4.3 的 HTTPS 准备增加 discover（仅 capabilities）和 partial（完整 Read，加仅 apply）。只在来宾的独立测试 ACL 中增加上述两个路径授权，不能修改随包的 ACL。使用原生 ACL 核对这两个账户和 limited 的实际授权，确认 partial 能访问 apply 且无 resume 权限。

复验历史包时将对应提交的整套 `tests` 目录带入隔离来宾。0.6.6 使用 `9eadd6f` 中的 `tests/p2/common.php`，0.6.7 使用同版 `tests/support`。按预先选定的构建执行对应命令。脚本在首次配置前及后续每次获取 capabilities 时核对以下三项。

| 来宾命令 | 平台版本 | 插件版本 | 兼容等级 |
| --- | --- | --- | --- |
| `php tests/p4/lab45.php` | 26.7 | 0.6.6 | Full |
| `php tests/p4/lab45.php --candidate=0.6.7` | 26.7 | 0.6.7 | Unsupported |
| `php tests/p4/lab45.php --full=0.6.7` | 26.7 | 0.6.7 | Full |
| `php tests/p4/lab45.php --candidate=0.7.0` | 26.7 | 0.7.0 | Unsupported |
| `php tests/p4/lab45.php --full=0.7.0` | 26.7 | 0.7.0 | Full |
| `php tests/p4/lab45.php --candidate=0.8.0` | 26.7 | 0.8.0 | Unsupported |
| `php tests/p4/lab45.php --full=0.8.0` | 26.7 | 0.8.0 | Full |
| `php tests/p4/lab45.php --candidate=0.8.1` | 26.7 | 0.8.1 | Unsupported |
| `php tests/p4/lab45.php --full=0.8.1` | 26.7 | 0.8.1 | Full |
| `php tests/p4/lab45.php --candidate=0.9.0` | 26.7 | 0.9.0 | Unsupported |
| `php tests/p4/lab45.php --full=0.9.0` | 26.7 | 0.9.0 | Full |

[0.7.0](../../docs/m4a1-device.md)、[0.8.0、0.8.1](../../docs/m4a2-device.md) 和 [0.9.0](../../docs/m4a3-device.md) 的设备复验分别使用全新来宾，lab45 开始时须无本地授权。

其他参数、版本或等级组合会导致复验失败。参数仅指定预期结果。复验 0.6.7 时，用 `c28c154` 构建候选包并验证 Unsupported。候选包通过下述三组回归后，用包含资格变更的源码重新构建，在另一台全新来宾验证 Full。`c28c154` 的测试只接受候选包参数，最终包使用 `fe822ec` 的测试目录执行 `--full=0.6.7`。

安装包可在 net/external-nat/work/pkg 下取得。核对来宾 sha256 与导出文件。相同版本的不同构建需独立核实，不能用候选包替代终验包。测试限于隔离网络，每组回收临时账户，测试 ACL 随实例销毁。

从 macOS 制作源码介质时，可用 `git archive` 导出已提交的源码，避免附带宿主扩展属性。若使用含 macOS 扩展属性的 tar，先核对归档摘要，在来宾空目录用 `tar --no-xattrs -xf` 解压并核对文件内容。

## 0.6.6 和 0.6.7 复审回归

unit46 默认在 SQLite 拒写时连续注入两次零字节写入。--partial 在撤销后的最后一次采样注入违规，同时让两次锁文件写入各写 11 字节。两种路径均验证当前事件和偏差、未核清禁开以及重新打开锁文件后拒绝解除。

按 P4.5 准备来宾，按表中版本选择 lab45 命令。依次执行 lab45、lab44、lab46，每组前后验空。lab45 在再次注入前验证立即 Restore 已完成持久确认且匹配 PF。lab44 增加规则已空但重叠任务尚未核清的反例。lab46 会短暂写入无效授权、恢复原值，最后不可逆退役并模拟提交后连续两次回读失败。只能在隔离来宾最后执行，结束后销毁该实例。

0.6.7 最终包在安装、建库、启用挂载并验空后，先正常关机再用原实验磁盘启动。检查早期和启动钩子、`admin.php status` 的核清状态与 `inspect-anchors`。重新挂载只读介质、恢复两个临时别名并核对 Web GUI 证书后，再执行三组测试。保留原库，不重复初始化。
