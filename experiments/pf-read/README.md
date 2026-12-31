# libpfctl 结构化读取实验

2026-12-31 · [C 探针](pfread.c) · [对照脚本](compare.php) · [现行读取器](../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/RuntimeReader.php) · [三种双读方案的性能对照](performance.md) · [按需读取和紧凑 JSON 实验](optimized.md)

[专用 RDR 与 Filter 并行实验](parallel.md)在同一程序中比较串行和并行读取，另测各阶段耗时。使用 `pair parallel` 取得两份快照。`pair opt-time` 和 `pair parallel-time` 另在第三行输出计时数组。

[26.7.11p3 五组实测](cache.md)比较系统 pfctl、Ports 原型和按句柄缓存 Netlink family ID 的原型。串行与并行分别计时，另用系统调用跟踪和命令分类重放核对发送次数。

**结论**　OPNsense 26.7 Nano 上的 libpfctl 0.17 能读取当前插件所需的五类清单以及 PF 状态和根 Anchor 名称。可以继续做读取层迁移。这个实验没有实现生产用的结构化挂载、冲突、归属和退役判据，不能直接替换 RuntimeReader。现行插件、接口探针和构建均未改变。

## 环境和方法

Incus astra/dev 的 lab-host 内一次性 KVM 来宾。沿用 [M3 镜像摘要](../../tests/m3/lab#L25) 校验 Nano amd64，FreeBSD 15.1-RELEASE-p1，PHP 8.5.8。QEMU 所在网络命名空间仅有回环，两张虚拟网卡使用各自的受限用户网络，无端口转发。串口管理，实验文件通过只读光盘传入。来宾关机后已清理临时磁盘和介质。

本次用 Clang 和 LLD 交叉编译，使用 FreeBSD 15.1-RELEASE 的 base.txz 和按 [Ports distinfo](https://github.com/opnsense/ports/blob/26.7.11/net/libpfctl/distinfo) 校验的 libpfctl-15.1_4 源码作为编译和链接输入。来宾运行时由 ldd 确认使用镜像自带的 /usr/local/lib/libpfctl.so.0。没有替换来宾共享库。下面是具有对应开发文件时的原生编译参考，本次未在来宾运行编译器。

```sh
cc -O2 -Wall -Wextra -Werror -pthread -I/usr/local/include -L/usr/local/lib -o pfread pfread.c -lpfctl
```

探针只发查询请求，不要求清零计数。[pfctl_open](https://github.com/opnsense/src/blob/26.7.11/lib/libpfctl/libpfctl.c#L75-L92) 会以读写方式打开 /dev/pf。本次由来宾 root 执行，未验证其他身份。main 读取主表，full 加读专用范围。各阶段按序号读取，重查数量和 ticket，分别查询 RDR、NAT 和路由地址池。只展开夹具所用的匿名数字块，不展开独立第三方业务。进程退出非零、标准错误或 JSON 不完整时结果不可用。

对照脚本用两次 RuntimeReader 读取夹住两次独立的结构化读取。检查两次 JSON 一致，比较主规则分段、顺序、动作、调用名及直接 RDR 目标。full 还用 PfObservation 核实旧路径的稳定性和挂载，将自有规则解析为字段并逐项对照。原生主表未逐条核实每个匹配选项。

## 真实 PF 结果

| 对照参数 | 结构化规则数 | 调用数 | 核对内容 |
|---|---:|---:|---|
| main | 96 | 0 | 原生主表和名称可用性。启动后和恢复原生主表后均通过 |
| empty | 14 | 9 | 前后独立调用、内联通配、直接 IPv4 UDP 与 IPv6 TCP RDR、NAT 和 BINAT，专用范围为空 |
| owned | 19 | 9 | 另有 IPv4 TCP 和 IPv6 UDP DNAT 各一对，IPv6 TCP 直连一条，核对标签、方向、端口、掩码、状态和 TCP flags 等 |
| child | 19 | 9 | 专用范围新增 sub/deep，直属子项为 sub，旧路径递归显示两层 |
| paths | 10 | 9 | 绝对、相对、上溯及两层匿名调用的路径和通配标志 |
| features | 5 | 3 | 取反地址表、动态接口地址、端口范围、route-to 设备与地址 |
| pools | 3 | 0 | 双目标 round-robin RDR 和 IPv6 /64 BINAT 前缀 |

peer 中另有与自有 IPv4 入口同端口的转发。删除自有规则后 empty 再次通过，另用 pfctl 核实 peer 的转发仍在。没有测试真实流量。将 child 误作 owned、专用范围只有陌生 block、保持条数但把 TCP keep state 改为 modulate state，均未通过 owned。最后一项旧解析器拒绝该行，独立查看 C 结果也确认 state 从 1 变为 2。只改 log 的对照发现初版投影遗漏日志标志，补入 log 和 logif 后，实际读到 log 从 0 变为 1。

## 复现顺序

后续性能实验中来宾曾报告匿名 Anchor 栈溢出。当前 main.pf 使用独立命名子树，规则及调用数不变。paths 的结果仅保留为历史语义观察，常规复测不加载该夹具。

仅在可销毁的隔离来宾中使用。下面的夹具会替换来宾主规则。准备 vtnet0、vtnet1，将实验文件和探针放在 /mnt，插件 Clemon/ExternalNat 下的 PHP 文件放在 /mnt/lib。先确认原生主表已加载，external-nat 名称未使用。

```sh
export ENAT_DISPOSABLE_LAB=1
install -m 0500 /mnt/pfread /tmp/pfread
php /mnt/compare.php main
# 首次注册前，以下查询预期非零
/tmp/pfread full >/dev/null

pfctl -f /mnt/main.pf
php /mnt/compare.php empty
pfctl -a peer -f /mnt/peer.pf
pfctl -a external-nat -f /mnt/owned.pf
php /mnt/compare.php owned
echo 'block all' | pfctl -a external-nat/sub/deep -f -
php /mnt/compare.php child
pfctl -a external-nat/sub/deep -f /dev/null
php /mnt/compare.php owned
pfctl -a external-nat -f /dev/null
php /mnt/compare.php empty
pfctl -a peer -Psn
pfctl -a peer -f /dev/null
for f in pools features
do
    pfctl -f "/mnt/$f.pf" && php /mnt/compare.php "$f" || exit 1
done
```

## 正式接入前的差异

- 同名对象存在、主表调用存在和专用范围为空是三件事。恢复原生主表后两处调用已经消失，同名对象仍短暂可读。名称消失后 full 读子项报 ENOENT。此时 pfctl 的 -Psn 和 -Psr 都在标准错误报告失败但退出码为 0，现有 RuntimeReader 也检查标准错误。不能将失败当成空清单。
- 原生枚举包含 _pf、_1 等默认文本清单隐藏的名称。直属子项非空足以阻止验空，不能把它当成递归清单。根级 `*`、`/*` 和第一层的 `../*` 在该内核上 wildcard 为假。匿名块内的 `*` 为真。第二层的 `../*` 读回 `..//*`，relative 为 2，wildcard 为真。需要同时保留所属路径、调用名、相对层级和标志。实验不放宽正式挂载限制。
- 传统 NAT、BINAT 在该夹具中也从 PF_RDR 池读到转换地址，不能只看 PF_NAT 池。探针里的 target 是单成员 PF_RDR 池的便捷投影，业务分类仍需看阶段、动作和池属性。
- 这个 ASCII 夹具探针只投影选定字段，尚未覆盖所有规则修饰项、地址类型、异常响应和并发重载。字段缺失或语义不明需保留 Unknown。ticket 仅针对单个规则集，不能替代跨清单双读。未测注册阶段时限、生产机补丁版本、接口探针合并、打包、Controller 或真实第三方租约。
