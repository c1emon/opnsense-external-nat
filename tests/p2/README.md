# P2 隔离复验

只在可销毁的隔离环境执行。测试目录不随插件打包。样例唯一来源为 Controller 的 `contracts/gateway/v1/examples`，默认从同级仓库读取，来宾内用 ENAT_EXAMPLES 指向从该仓库复制的目录。先核实样例与 `57be50b` 一致。

## 本地

在无外网的 root 测试容器内，准备 PHP CLI、SQLite3 和 SimpleXML。以下命令从构建树根运行。unit-api 使用 MVC 替身，simulation 使用内存设备替身和临时 SQLite 库，均不验证原生 ACL 或真实转发。

```sh
set -e
php tests/p21/policy.php
for test in tests/p2/unit*.php; do php "$test"; done
```

## QEMU

本地 QEMU TCG，OPNsense 26.7 CE Nano amd64，外层容器网络为 none，不挂宿主目录。三张 virtio 网卡分别使用独立的 restrict=on 用户网络，实验 MAC 为 52:54:00:00:77:00 到 02，不映射宿主端口。默认 LAN vtnet0 为 192.168.1.1，WAN vtnet1 由 DHCP 获取 10.0.2.15。第三张网卡预留给改绑实验。经只读光盘送入 stable/26.7 的 Mk、Templates、插件源码、测试与样例。用来宾串口进入 sh，在构建树根目录执行。

```sh
export ENAT_DISPOSABLE_LAB=1
export ENAT_EXAMPLES="$PWD/contracts/gateway/v1/examples"
admin=/usr/local/opnsense/scripts/external-nat/admin.php
ifconfig vtnet1 inet 10.40.0.2/24 alias
ifconfig vtnet1 inet 10.40.0.3/32 alias
(cd net/external-nat && make check && make package)
# 选取本轮刚生成的版本安装，升级前须确认上轮已验空
pkg add -f net/external-nat/work/pkg/os-external-nat-0.4.1.pkg
pkg check -s os-external-nat
# 仅限首次全新部署，确认没有旧库、同名规则或其他待应用更改
php "$admin" initialize-new
php "$admin" enable-anchors 0
configctl filter reload
php "$admin" inspect-anchors
php tests/p2/lab22.php
```

每组从空声明和空 Anchor 开始，失败后停止，先核对已保存配置、声明和实际 PF 再处理。不得用真实网关或正式 Controller 绕过 Unsupported。

## P2.3

更新源码与测试后，按上面的构包和校验步骤安装 0.4.2，不重复建库。运行 `php tests/p2/lab23.php`。脚本仅在指定来宾执行，临时移除并恢复 10.40.0.2。运行前确认 WAN 有两个实验附加地址，期间不修改系统配置。通过进程内替身拦截一次设备采集路径，独立计数实际 PF 加载。

## P2.4

安装 0.4.3 后运行 `php tests/p2/lab24.php`。脚本会临时移除并恢复 10.40.0.3，检查重算前的 PF、独立操作后的版本及本地 commit 的重算结果。使用 unit24 检查管理员转换冲突、证据缺失和两种等待顺序。
