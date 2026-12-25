# P3.1 持久保护与启动核清

## 基线和边界

2026-12-25 在本地 Colima 的 Linux arm64 容器使用 QEMU TCG，外层网络为 none，不挂宿主目录。OPNsense 26.7 CE Nano amd64 压缩镜像与镜像站同版 SHA-256 一致。三块 virtio 网卡使用独立 restrict=on 用户网络，未转发宿主端口。源码、stable/26.7 的 Mk、Templates 和 Controller 样例经只读光盘送入。CPU 选 qemu64，max 在首次加载 ZFS 的 AVX2 路径发生内核异常。换光盘采用关机后更换，运行中更换曾触发 SATA 超时。

本地 Controller 为 f002dc2，样例树为 4f128656e5be83e27b6382c78c5a1093a84a9d82。相对 57be50b，contracts/gateway 和 docs/gateway-api.md 无变化。没有运行正式 Controller、M2、真实网关或生产测试。实验库 v6 只允许全新初始化。

## 热日志与挂载

先在 Linux 容器和来宾运行 tests/p3/journal.php。使用私有临时库、两页缓存、未提交的挂载开关变更和大字段写入，写入进程停在事务中，由父进程发送 SIGKILL。先证实只读连接拒绝读取，再经同一操作锁打开不带 CREATE 的读写连接，交给 SQLite 回滚。独立只读复核挂载设置与 revision 不变，日志消失，重复恢复无变化。缺库时不建库。

在第一轮 P3.1 中间构建中安装 early 脚本，显式初始化空实验库并开启挂载。只在该一次性库复用上述写入子进程并中断，确认 9728 字节回滚日志存在，admin.php export 返回 1。同步磁盘并重启，串口显示 early 的 templates 后执行 external-nat，随后为 carp 和 rc.bootup。未手动重载，启动后日志消失，revision 仍为 1，inspect-anchors 返回 emptyVerified=true、anchorRisk=false，pfctl -Psn 与 -Psr 分别读到两个主调用点。此项证明 early 时序及空库挂载，不证明断电恢复或业务重放。

第二轮将验空的中间库另存，未初始化时 early 明确告警，系统继续启动。挂载失败由管理员核实存储、专用名称及待应用草稿后协调重载。插件不执行全局 Apply。

## 原生回退信号

在来宾运行 tests/m12/native-config.php 的临时副本，仅更新最后一项 snapshot 断言以匹配当前结构。原生配置目录重定向至临时合成目录。损坏合成 XML 后，原生恢复至测试版本 2，isValid 仍为真。同一进程的 audit 日志先有尝试，后有 restored 加绝对备份路径。实际配置目录由来宾 MVC 配置确认为 /conf。未破坏真实 /conf/config.xml。

RestoreAudit 只匹配本地 root 私有 audit 最新日志末尾 256 KiB 中、同一主机和进程、同一格式的完整尝试与成功行，且成功路径限定在 /conf/backup。合成目录本身不触发限制。原生启动早于日志服务、轮转、语言或格式变化、工厂恢复、记录缺失均可能漏检。未证明所有自动回退可识别。依据见 [Config.php](https://github.com/opnsense/core/blob/26.7/src/opnsense/mvc/app/library/OPNsense/Core/Config.php) 和 [rc.bootup](https://github.com/opnsense/core/blob/26.7/src/etc/rc.bootup)。

单纯原生回退后，管理员先隔离并核实账户、ACL、接口和防火墙，检查本地 admin.php status 中的 revision 与 rollbackId，再运行下列命令。必须同时匹配当前版本和事件，解除本身不加载 PF。历史数据库与整机快照恢复仍须人工隔离和 Controller 全量复核。

```sh
php /usr/local/opnsense/scripts/external-nat/admin.php acknowledge-rollback <revision> <rollbackId>
```

## 本地模拟与审查

在无网络的临时 root 容器，运行 tests/p21/policy.php、tests/p2/unit*.php 以及 tests/p3 下的 confirmation、incident、journal、readback、recover、rollback 六个 PHP 脚本。除热日志外，设备边界使用替身，SQLite 使用真实临时库。覆盖待核实中断、解除事务中止、成功与解除提交后读回故障、未决与删除、严重偏差写入失败后保留可信阶段及同一事件、删除最后一项后的禁开、审计正反例、同值易失标记清理、版本和事件校验。审查修正了手工重试扩大范围、解除回读与原成功混淆、二次核实时遗漏违规、缺少逐项限制、未挂载回退解除及易失标记问题。

## 0.5.1 来宾复验

最终实现通过来宾 make check、make package、pkg add -f、pkg check -s。新库初始化并经实验管理员一次挂载后，手动调用 start 脚本，再执行 tests/p3/lab31.php。原成功版本补入待核实限制，核清后保留成功历史并撤净。删除后重建并在隔离专用 Anchor 将端口改为 9443，观察确认 PortViolation、Stopped 和实际撤净。删除最后一项后 inspect-anchors 确认空，status 的两项使用量均为零，健康为 Degraded，仍有一个 PortViolation 事件。来宾正常关机。

本轮未在整机重启中注入每个提交故障，实际重启只验证 early 热恢复与主调用点。最终构建的 start 脚本是来宾内直接执行。真实调度、退避与跨重启运行复验分别留到后续阶段。错误端口实验仅确认 PF 读回，没有生成外部流量。
