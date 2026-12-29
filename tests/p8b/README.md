# P8B.1 一次性来宾准备与验空

在仓库根目录运行 `sh tests/p8b/run.sh`。仅使用本机已缓存的固定 PHP 镜像，禁网、只读，检查参数、授权边界、空库保护和设备脚本语法。该测试不覆盖 FreeBSD、VNET、PF、HTTPS、ACL 或 Controller。

## 已获授权的隔离环境

仅限独立、无外网、可销毁的 OPNsense 26.7 Nano amd64 来宾。沿用 [P8A.1 设备准备](../p8a1/device.md) 与 [M4A.6 双包构建](../m4a6/README.md) 的三张网卡、MAC、只读介质和串口。介质保留 Mk、Templates、net、tests/m4a2、m4a3、m4a5、m4a6、tests/support/common.php，另带 tests/p8a1/{backend.sh,echo.php} 和 tests/p8b/{device.php,policy.php,backup.php}。无需 trace。核对介质摘要后用 tar --no-same-owner --no-xattrs 解到来宾 `mktemp -d /tmp/p8b.XXXXXXXX` 创建的目录并进入。确认该临时根目录为 root 所有、0700，避免保留制盘用户的 UID 或目录权限。勿用于常驻或已有库的设备。

在来宾串口 sh 逐步执行。任一步失败即停。构建脚本会修改全新 WAN、安装默认包和实验包、启用锚点并重载过滤器。保留两版摘要和验空结果。后端通过 m4a5 适配 m4a3 的旧版本检查，只启动一次。vtnet1 唯一 IPv4 为 10.40.0.2/24，保留 fd40::2/64 和双栈转发。

```sh
export ENAT_DISPOSABLE_LAB=1
# 当前 P7 包的 cron 动作为 tick，旧验收脚本仍检查 inspect。仅调整临时副本。
sed -e "s@tests/m4a5/VerifiedBuild.php@tests/m4a6/VerifiedBuild.php@" -e "s/external-nat inspect/external-nat tick/" tests/m4a5/build.sh > build-p8b.sh
sh build-p8b.sh
php tests/p8b/device.php empty
sh tests/p8a1/backend.sh
php tests/p8b/device.php configure 0 8
php /usr/local/opnsense/scripts/external-nat/inspect.php
```

- HTTPS 直测使用 `configure <存量> <批量>`。存量取 0、50、100、500，批量取 1、8。先核对 100 + 8 的结果与清理，再决定是否扩到 500。Controller 独立组使用 `configure controller 32` 或 `configure controller 100`，1、8、32 条用 32，100 条用 100。配置后运行一次巡检并确认 Ready 再启动 Manager。
- CLI 只检查和变更空库授权，不创建账号或凭据。保持巡检运行。每组仅一个业务写者，预置、测量、撤销均走该组 HTTPS 客户端或 Controller。仅在管理侧用已授权的临时 API 身份和可信 TLS，检查 capabilities 的 Read、Write、Full 和唯一 IPv4/DNAT/TCP/Static 组合，multipleExternalEntries 为空。limits 的 maxBatch 为 8，maxMappings、maxEndpoints 在直测时均为存量加批量，在 Manager 组均为所选授权档 32 或 100。
- 从 0 编号，wan 的 10.40.0.2 TCP 20000+i 转到 10.92.0.40 TCP 30000+i。策略限制两个端口范围，逐项配对由写者和验收检查。WAN 从 10.40.0.1 使用新连接，发送恰好 15 个可打印 ASCII 字符加 LF，核对完整回显及来宾 /tmp/p8a1.receipts 中本次新增的 `TCP4 <目标端口> <探针标识>` 行。508 个监听与收据跨组复用，按起始偏移区分，避免引用旧收据。
- 由原写者撤销并确认无残留，停止写者，再按原参数清授权并复查。clear 要求现有授权完全匹配，拒绝代删业务记录。空库和空锚不证明旧连接已断开。争锁、超时、撤销不确定或验空失败时停止扩量，先核实现场，不盲重试。最终销毁本轮临时环境。

```sh
php tests/p8b/device.php clear 0 8
php tests/p8b/device.php empty
```

## SQLite 在线备份影响

在同一已授权来宾、同一 root 私有临时目录内，按测量计划并行执行一次 `php tests/p8b/backup.php`。脚本用只读连接打开 `/usr/local/var/external-nat/state.sqlite`，调用 SQLite 在线备份 API，不取插件操作锁。副本位于该临时目录的 `backup/state.sqlite`，已有 backup 目录即停止。保留失败现场，副本不外传，随来宾销毁。

成功仅输出 JSON 摘要。started_us 为来宾 Unix 微秒，backup_us 只计备份调用，check_us 单计重新只读打开副本后的完整性、外键及基础结构检查。根据两侧时钟和业务请求时间确认是否实际重叠，未重叠不能推断并发影响。此项不验证恢复能力。
