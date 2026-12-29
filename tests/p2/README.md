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

## P2.1 历史包

只配合 0.4.0 同版源码和脚本在独立空白来宾复验。vtnet1 使用 MAC `52:54:00:00:77:01`、静态 10.40.0.2/24。沿用上文环境变量和只读介质，先执行 `php tests/p21/policy.php`，构建安装 0.4.0，核对包、初始化、启用挂载、重载并验空。依次运行 `php tests/p21/lab.php load`、`reads`、`drift` 三种模式，每组都须确认声明及 Anchor 为空，失败即停。不要运行 0.4.1 的 lab22。

## P2.3

更新源码与测试后，按上面的构包和校验步骤安装 0.4.2，不重复建库。运行 `php tests/p2/lab23.php`。脚本仅在指定来宾执行，临时移除并恢复 10.40.0.2。运行前确认 WAN 有两个实验附加地址，期间不修改系统配置。通过进程内替身拦截一次设备采集路径，独立计数实际 PF 加载。

## P2.4

安装 0.4.3 后运行 `php tests/p2/lab24.php`。脚本会临时移除并恢复 10.40.0.3，检查重算前的 PF、独立操作后的版本及本地 commit 的重算结果。使用 unit24 检查管理员转换冲突、证据缺失和两种等待顺序。

## P2.5

使用 0.4.4，仍从同一 v5 新建实验库开始。各组均要求进入时没有声明、规则和未决操作。运行前复制 tests/p21。测试在根目录执行，每步失败先停下核实。

```sh
set -e
php "$admin" status
php "$admin" mappings
for mode in load reads drift; do php tests/p21/lab.php "$mode"; done
php tests/p2/lab25.php
php tests/p2/late.php
```

lab25 故意移除一个实际规则对，验证另一条删除时没有补回缺失项。随后在最终保存及删除登记的独立回读时注入故障。late 的监督进程只终止它刚创建且已核对 PID 和 Pending 版本的 PHP 子进程，真实 pfctl 继承锁和输入管道。确认锁忙后才交付该尝试的规则，观察迟到写入及撤销核实。

### HTTPS

本轮从来宾内经回环访问 OPNsense.internal 的原生 443，使用来宾本机 Web GUI 的公开证书文件作为信任锚，验证主机名和证书链。探针与 Controller 互相独立。

使用两个全新实验账户。read 只有 External NAT Read，write 有 Read 和 Write。不要复用管理员凭据。由实验管理员在来宾准备私有的 `/root/enat-accounts.php`，属主 root、权限 0600。它提供 `Clemon\ExternalNat\disposableUsers(): array`，仅在内存中为 read 和 write 两个键返回各自的 Basic 认证字符串，内容为临时 API key、冒号和临时 secret。函数应在退出时回收临时账户。文件和凭据均不随仓库或包分发。

先设置 `ENAT_SMOKE=1 php tests/p2/https.php` 验证权限和空授权，再运行 `php tests/p2/https.php` 对照三组 M1 请求。原样例的 revision 在场景内映射到来宾实际版本，结果按身份、版本关系和副作用核实。

### 新连接和草稿隔离

在可销毁来宾另建两个 VNET jail。先确认 epair0、epair1、opt9、两个 jail 名和下列地址都没有占用。内核 IPv4 转发须已启用。以下操作完全位于来宾内。

```sh
jail -c name=enatclient persist vnet
jail -c name=enatserver persist vnet
ifconfig epair0 create
ifconfig epair1 create
ifconfig epair0b vnet enatclient
ifconfig epair1b vnet enatserver
ifconfig epair0a inet 10.41.0.2/24 up
ifconfig epair1a inet 10.51.0.1/24 up
jexec enatclient ifconfig epair0b inet 10.41.0.3/24 up
jexec enatserver ifconfig epair1b inet 10.51.0.10/24 up
jexec enatserver route add -net 10.41.0.0/24 10.51.0.1
jexec enatclient route add -net 10.51.0.0/24 10.41.0.2
```

由来宾实验管理员临时添加启用的 opt9，绑定 epair0a 和 10.41.0.2/24。保留一条未应用的 opt9 TCP 阻断草稿，源为 10.41.0.3，目的任意。不要重载。运行 `php tests/p2/traffic.php`，核实建连、回包、删除以及主规则和配置摘要。核对没有并发变动后由实验管理员恢复原配置。最终验空，导出实验包并销毁来宾。

## 0.4.5 定向回归

按前述步骤在一次性来宾安装 0.4.5。只在全新实验库初始化和挂载一次。先执行本地单元测试，再在来宾按顺序运行以下脚本，任一步失败先停止并核实现场。

```sh
php tests/p2/lab26.php && php tests/p2/lab25.php && php tests/p2/lab24.php &&
php "$admin" export && php "$admin" inspect-anchors
```

unit26 使用设备替身控制冲突发生时点。lab26 在专用 Anchor 临时写入错误目标，用实验库的 SQLite 触发器中止更新，核对合法入口、停撤及重复偏差恢复。lab25 还会在连续两次回读失败时检查另一条错误转发的停撤依据。不得在共享网关或保留业务数据的库执行。
