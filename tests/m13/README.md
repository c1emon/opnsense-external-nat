# M1.3 隔离复验

只在无外部路由、无共享业务的可销毁来宾执行。使用全新安装的 26.7 CE Nano。旧预览包不支持原地升级。检查 wan 为 vtnet0、10.40.0.2/24 和 2001:db8:2::1/64。外层只保留回环，QEMU 用户网络设置 restrict=on，WAN 启用 IPv4 和 IPv6，IPv6 前缀为 2001:db8:8::/64。管理网只向外层回环转发 8443 到 192.0.2.1 的 443。按串口核实自签证书。

复制当前 net/external-nat（含 Makefile、pkg-descr、src 和 contrib）及 tests/m12、tests/m13 到新构建树。使用与目标匹配的 FreeBSD 构建环境，make package 会通过 contrib 编译辅助程序。以下使用来宾 sh，从构建树根目录开始。仅管理员可执行本地管理命令。旧预览包的数据目录与权限均不复用。

安装前确认管理员已预留 `external-nat` 和专用标签，主规则及 Anchor 清单无同名项或引用。以下初始化命令只可用于管理员核实的全新来宾。

```sh
(cd net/external-nat && make check && make package && pkg add work/pkg/os-external-nat-0.2.3.pkg)
helper=/usr/local/libexec/external-nat-ifprobe
pkg which "$helper"
"$helper" vtnet0
export ENAT_DISPOSABLE_LAB=1
admin=/usr/local/opnsense/scripts/external-nat/admin.php
sh tests/m12/configd.sh unavailable
php "$admin" initialize-new
php "$admin" enable-anchors 0
configctl external-nat snapshot
php tests/m12/sqlite.php
php tests/m12/v1-get.php
php tests/m13/routes.php
sh tests/m12/configd.sh ready
php tests/m13/interfaces.php
php tests/m13/pf.php
```

## 挂载与重载

授权后须在运行 `inspect-anchors` 前由实验管理员协调重启或系统重载。确认两个调用点分别唯一且位于末尾。

复验同名抢占时，在首次加载新调用点之前，先确认 `pfctl -s Anchors` 无同名项。将下方实验规则的标签改为 otherPlugin 后由实验管理员加载到新名称，再执行 `configctl filter reload`。检查两个主调用点均未注册，陌生规则仍在且 `php "$admin" inspect-anchors` 拒绝验空。管理员核实并撤掉自己的夹具，正常重启后核对 `pfctl -Psn`、`pfctl -Psr` 和验空结果。空挂载时再次重载须保留两个调用点。

重启后重新进入实验构建树，设置 `export ENAT_DISPOSABLE_LAB=1` 和 `admin=/usr/local/opnsense/scripts/external-nat/admin.php`。

## WAN 授权与对照

在隔离实验配置中准备三个互不继承权限的临时账号。前两个分别只授予 `page-external-nat-read` 和 `page-external-nat-settings`。第三个账号在一次性来宾引导时直接写入实验配置，仅赋予旧权限 `page-externalnat-read`（新版本的 ACL 界面不再提供该选项）。在外层私有内存目录 `/run/extnat` 准备对应的 `legacy.netrc`。与下文的证书及两个新账号一起就绪后，运行 `bash tests/m13/read-api.sh naming`。新 Read 读取新 status 应为 200，旧权限访问新路径和新 Read 访问旧路径均应为 403。

用 Settings 账号登录 `/ui/external_nat`，确认页面引用 `/api/external_nat/settings/get`，旧 UI 路径不显示插件内容。检查旧 configd 命令不能返回快照，包清单无旧脚本和旧钩子。CLI 路由夹具独立验证宽权限场景下的模块拼写检查。

下文按 vtnet0 示例。若隔离网关的 wan 为 vtnet1，来宾接口命令改用 vtnet1，外层先设 `export ENAT_LAB_WAN=vtnet1`。固定 PF 夹具仍要求原 vtnet0 拓扑。辅助程序输出一个 JSON 对象，字段见[技术设计](../../docs/design.md)。以下 ifconfig 命令只供实验管理员构造样本和独立对照。

外层在 `/run/extnat` 准备与 M1.2 相同的临时 lab.crt、read.netrc、settings.netrc。先执行 `bash tests/m13/read-api.sh denied`。来宾核对当前 revision 1 后执行以下步骤，其他版本使用实际核实的值。

```sh
php "$admin" allow-wan-read 1
sysctl net.inet6.ip6.use_tempaddr=1
ifconfig vtnet0 inet6 accept_rtadv
ifconfig vtnet0 inet6 2001:db8:2::12 prefixlen 64 pltime 0 vltime 1800 alias
ifconfig vtnet0 inet6 2001:db8:2::16 prefixlen 64 anycast alias
ifconfig vtnet0 inet6 2001:db8:2::18 prefixlen 80 pltime 300 vltime 4294967295 alias
rtsol vtnet0
ifconfig -L vtnet0
```

在外层运行 `bash tests/m13/read-api.sh allowed`，逐址对照普通和临时 SLAAC 的标志与寿命。首选寿命仍有效且两种 SLAAC 地址都在时运行 `bash tests/m13/read-api.sh mixed`，核实 ::18 的有效寿命为无限。可在来宾设置 `sysctl net.inet6.ip6.dad_count=20`，执行 `ifconfig vtnet0 inet6 -no_dad` 并新增同前缀 ::14，立即重复采集，完成后恢复原计数。

保持授权，用 QEMU 断开实验 WAN 的载波，运行 `bash tests/m13/read-api.sh down`，两族必须 NotReady 且不完整。恢复载波后核实静态地址。链路恢复可能丢失临时添加的样本，需要时重新注入。仅在可销毁来宾内临时移走已安装的辅助程序，运行 `bash tests/m13/read-api.sh unavailable`，确认 503。恢复原文件后用 `pkg check -s os-external-nat` 和 allowed 复验。

保持 WAN 读取授权，运行 `ENAT_LAB_TRANSPORT=loopback bash tests/m12/read-api.sh`。

## PF 只读探针

仅在管理员预留且验空成功的实验来宾中手工注入 [static.pf](static.pf)。下列 pfctl 加载由实验管理员发起，探针只读。若存在未知规则或不确定归属，立即停止注入。

```sh
pfctl -Psn
pfctl -Psr | tail -3
pfctl -a external-nat -nf tests/m13/static.pf && pfctl -a external-nat -f tests/m13/static.pf
pfctl -a external-nat -Psn
pfctl -a external-nat -Psr
php tests/m13/probe.php
```

- 比较器的预期来自 [probe.php](probe.php)。无声明的 `inspect-anchors` 对任何非空挂载都须报风险。即使探针 Match，也不授予开放或清理权限。
- 从原夹具分别派生只保留第一行、两条目标改成 .11、标签全部替换为 otherPlugin 三种输入。每次先预检再加载，核对探针及串口。用 nobody 直接运行探针验证读取失败。仅处理自己注入的夹具。
- 在一次性系统中保存 `pfctl -Psn` 输出。分别在副本末尾重复 rdr 调用点，或在原调用点前插入无标签的管理员 rdr 指向 .11，依次比较同端口、不同端口和目的为 (vtnet0) 三个条件。仅在确认测试机原主转换输出可重新加载后，由管理员使用 `pfctl -Nnf` 预检及 `pfctl -Nf` 加载这些主转换副本。每次检查主规则、子规则和探针。还原原主转换与正确样例。
- 让 vtnet0 加入实验接口组 uplinks，把前置管理员规则改为 `rdr on uplinks`、`rdr pass on vtnet0` 和 `rdr log on vtnet0`。逐个验证同端口阻止、不同端口排除。最后恢复原主转换、移除实验组。0.2.2 的无声明钩子在子规则非空时会跳过两处注册，不能再按历史 0.2.0 的结果预期继续挂载。
- 核对精确规则对为 Match、改写目标或陌生标签为 Different、缺失放行为 Missing、无权读取或主调用重复为 Unknown。管理员冲突单独判断，子规则 Match 仍可能禁止开放。实验管理员撤去自己注入的规则，重复验空。脚本不自动改主规则，也不负责回退其他人的变更。

## 接口换绑隔离测试及撤权

确认管理口为 LAN，WAN 和 OPT1 使用不同设备及地址，WAN 读取已授权，且不存在其他待办。在实验环境为 WAN 与 OPT1 准备相互交换的 `/tmp/.interfaces.todo`，两项均为 `pending_action=relink` 并指定各自的新 `pending_if`。保持管理口不变。

先执行外层 `bash tests/m13/read-api.sh unavailable`。再由实验管理员执行 `configctl interface apply`，只执行运行变更，保留待办和旧配置。对照串口确认原 WAN 设备已持有 OPT1 地址、XML 仍指向原设备。重复 unavailable 检查，均须返回 503 且不含 interfaces。

来宾核实版本后执行 `php "$admin" deny-wan-read 2`，外层重复 denied。最后销毁来宾。
