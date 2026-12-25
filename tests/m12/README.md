# M1.2 隔离验证

仅在[专用实验环境](../../ROADMAP.md#隔离-vm-与验证记录)运行。先下载并校验官方 26.7 Nano 镜像，准备同系列插件构建树。启动 QEMU 前，移除外层 VM 或容器的外部网卡，确认仅剩回环且没有默认路由。只使用临时凭据。以下测试文件不随插件安装。

## 构建和安装

在隔离来宾的临时构建树中保留 [plugins stable/26.7](https://github.com/opnsense/plugins/tree/stable/26.7) 的 Mk、Scripts、Templates 和 Keywords，将本仓库的 net/external-nat 放在同级 net 目录，并将 tests/m12 复制到构建树根目录的 tests/m12，保留相对路径。确认是新装实验网关，未安装同名包，主规则及 Anchor 清单未占用 external-nat。

```sh
cd net/external-nat
make check
make package
pkg add ./work/pkg/os-external-nat-0.2.3.pkg
# 先在未初始化状态检查本地权限与连续失败清理
env ENAT_DISPOSABLE_LAB=1 sh ../../tests/m12/configd.sh unavailable
# 确认是全新实验实例后，管理员显式初始化一次
admin=/usr/local/opnsense/scripts/external-nat/admin.php
test ! -e /usr/local/var/external-nat && php "$admin" initialize-new
configctl external-nat snapshot
env ENAT_DISPOSABLE_LAB=1 sh ../../tests/m12/configd.sh ready
```

检查初始 revision 0、容量 0、挂载关闭，目录与库为 root 所有且权限分别为 0700 和 0600。初始库不存在或无法读取时，snapshot 返回结构化错误，不返回快照。`configd.sh` 在 26.7 隔离来宾中验证 nobody 被拒绝、root 和 wwwonly 的结果一致。unavailable 模式验证连续 5 次故障前后 `/tmp/tmpcfd_*` 文件数没有增长。测试时避免其他任务干扰计数。原目录存在时即使库已丢失也禁止重新初始化。普通访问无权建库。

仅在实验管理员已预留专用名称后，执行 `php "$admin" enable-anchors 0`。末尾是预期 revision。核实推进到 1，再用旧版本请求应失败，使用 1 重复请求不推进版本。对比执行前后系统配置内容和主规则，确认无自动 Apply。由实验管理员协调重启。检查实际 rdr 和过滤调用点顺序以及两类子规则均为空。安装和读取均不得主动触发全局 Apply。

## 配置行为

在来宾安装完成后，从构建树根目录运行以下命令。两组夹具只在独立临时目录写入。

```sh
env ENAT_DISPOSABLE_LAB=1 php tests/m12/sqlite.php
php tests/m12/v1-get.php
env ENAT_DISPOSABLE_LAB=1 php tests/m12/native-config.php
```

`sqlite.php` 使用包内 StateStore 和独立测试锁，检查初始化、版本、缺失、损坏、版本 0 非默认设置、同版本错误结构和矛盾行。父进程持有操作锁时，子进程初始化或启用必须在写入前被拒绝。释放后检查提交回读及幂等结果。子进程写入未提交的版本和额度后通知父进程，父进程在 SIGKILL 前后只应看到上次提交。此用例不模拟断电或存储介质损坏。

`native-config.php` 复现旧方案并与独立存储对照。测试使用独立的临时目录和合成 XML，先重定向原生配置目录，再创建 Config 实例。只输出测试标记。

- 两次插件保存之间插入另一个进程的修改，核实插件每轮重新加锁、重读和解锁后保留两个字段。
- 另一进程已保存模拟停止版本 3。比较旧视图直接保存、保存前重新加锁重读和原生 write_config 交回旧数组。最终读到 2 表示停止依据丢失。脚本断言重读保留新值及恢复后版本有效。旧视图直接保存及 write_config 是否覆盖须人工比对输出，若上游修复则重新记录结果，不以重现覆盖作为通过条件。该对照不证明所有原生表单都采用同一种保存路径。
- 在合成目录保留版本 2 的备份，版本 3 保存后模拟文件损坏。核对重新获取 Config 后可见的版本和有效性。同时让独立数据库保存模拟停止标记与挂载设置。验证原生旧视图保存保留该标记，插件更新不会覆盖管理员修改，XML 恢复到版本 2 后独立库仍处于版本 4。此项只验证配置类的行为，不能据此确认完整引导流程或跨重启检测能力。

## HTTPS 和 ACL

默认沿用同级 Controller 仓库 experiments/opnsense-api 的隔离管理拓扑。外层只有回环接口，client 命名空间仅连接实验 LAN，网关地址为 192.0.2.1。关闭 client 和 box 管理链路对路由通告的接收，核实没有 IPv4 或 IPv6 默认路由。通过串口比对证书指纹，匹配后才将证书放在 /run/extnat/lab.crt。

本地复验也可在只有回环接口的容器中用 QEMU TCG 启动同版 Nano，网卡使用 `restrict=on`。管理网仅将容器内 `127.0.0.1:8443` 转到来宾 `192.0.2.1:443`，不向宿主机发布端口。通过该回环端口读取证书并与来宾串口指纹比对，核实后再使用临时凭据。在此模式下设置 `ENAT_LAB_TRANSPORT=loopback`，脚本保持原 HTTPS 主机名和证书校验。此拓扑只用于本阶段管理路径验证。

使用两个互不继承权限的临时账户。在外层环境的私有内存目录 /run/extnat 中准备仅授予 page-external-nat-read 的 read.netrc、仅授予 page-external-nat-settings 的 settings.netrc，主机名均为 OPNsense.internal。执行 `bash tests/m12/read-api.sh`。

在同一实验来宾中，未初始化、暂时移开实验库或用损坏夹具替换实验库时，改用 `bash tests/m12/read-api.sh unavailable`，确认 Settings、capabilities、status 均返回 503，未授权仍为 403。只在无写入者的专用实验副本操作，核对插件没有自动建库或覆盖损坏内容。恢复同一份实验库后重跑正常测试。

脚本检查实际可用的读取路径、错误方法、两个 v1 GET 携带 `{}` 时的 HTTP/1.1 400 和权限正反例。26.7 的 Web 前端可能直接返回 HTML 或在 HTTP/2 下重置请求流。`v1-get.php` 用 MVC 和快照替身单测已安装的控制器，验证到达动作的非空请求体被拒绝。不能把前端拦截当作插件 JSON 错误响应的证据。M1.2 未提供受管写入接口，路径缺失不能作为写 ACL 的证据。M1.4 再以相同有效请求验证 apply。完成后关闭来宾并销毁专用实验资源。
