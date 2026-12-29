# IPv6 逐址 ioctl 对照实验

2026-12-25 · M1.3 后续实验 · [独立探针](probe.c) · [原有文本读取实验](../../docs/m1-validation.md#m13-接口和-pf-读回)

**结论**　建议以逐址 ioctl 作为后续 IPv6 属性来源。它能区分零标志、无限寿命、有限寿命到期及地址已消失。实测 `ifconfig -L` 在首选寿命有限、有效寿命无限的情况下显示 `vltime 0`，直接按过期解释会误判。未改插件、API、能力声明或打包，也未验证 Controller 联调。

## 环境和方法

本地 QEMU TCG，OPNsense 26.7 Nano amd64，FreeBSD 15.1-RELEASE-p1。外层容器只有回环，无默认路由，无端口转发。来宾 vtnet0 和 vtnet1 各接独立受限用户网络。vtnet1 接收 2001:db8:8::/64 的路由通告。vtnet2 和 vtnet3 接同一个无上联虚拟集线器，后者移入来宾内的 VNET jail 作为对端。使用一次性来宾串口，无插件账户或真实网关。

首组使用交叉编译的探针。FreeBSD 15.1-RELEASE 的 `in6_var.h` 与 OPNsense stable/26.7 对应文件逐字节一致。其余组直接在来宾用 Clang 19.1.7 编译相同源码。两种构建均复现混合寿命差异。另用 nobody 读取单地址和整个 vtnet2 成功，仅说明该实验环境的内核读取权限，未验证 Web 或 configd 集成。

每组顺序为探针、`ifconfig -L`、探针。按接口和规范化地址对齐，链路本地地址保留接口作用域。比较标志集合、前后到期时刻及剩余秒数，容许 1 秒取整差。7 组分别读取 3、8、2、3、3、10、3 条，共 32 次逐址观察，包含重复地址。地址与标志一致，有限寿命倒计时在容差内。3 个混合寿命地址共 4 次出现下述有效寿命差异。两种寿命均无限时，文本省略寿命字段。

| 样本 | ioctl 实测 | ifconfig 对照 |
| --- | --- | --- |
| 静态 ::1、链路本地 | 标志 0，两种寿命均 0xffffffff | 无目标标志，省略寿命 |
| 同前缀 SLAAC | 普通 0x40，临时 0xc0，两者剩余 14381 / 86381 秒 | 均有 autoconf，仅后者有 temporary |
| ::12、::16、::14 | 0x10 弃用、0x01 任播、0x02 检测中，::14 完成后为 0 | deprecated、anycast、tentative 与内核一致 |
| 对端已持有的 2001:db8:33::3 | 0x04 | duplicated |
| 第二个通告源退出后恢复 | 普通 0x40 → 0x48 → 0x40，临时 0xc0 → 0xc8 → 0xc0 | detached 随通告源退出出现，恢复后消失 |
| ::18、::19、::21 | 首选有限，有效无限。::19 剩余 178 / 无限 | ::19 显示 pltime 178 vltime 0，另两址同类 |
| ::20 自然到期，另行定时采集 | 先剩余 2 / 8 秒，再变为弃用 0 / 4 秒，移除后两次调用均返回 EADDRNOTAVAIL (49) | 先见 pltime 2 vltime 8，后见 deprecated pltime 0 vltime 4，最终消失 |

### 关键反例

探针输出 `t` 为单调时钟秒数，`p` 和 `v` 各为原始时长、到期时刻及计算出的剩余秒数。以下是 ::21 在首选寿命到期 35 秒后的同轮串口读数。地址仍在，只有首选寿命过期。

```text
vtnet1 2001:db8:2::21 t=320 flags=0x10 deprecated p=3@285/0 v=4294967295@0/inf
inet6 2001:db8:2::21 prefixlen 64 deprecated pltime 0 vltime 0
```

[内核读取路径](https://github.com/opnsense/src/blob/stable/26.7/sys/netinet6/in6.c#L449-L536)返回原始时长及有限寿命的到期时刻。先比较 `ND6_INFINITE_LIFETIME`，有限值再按 `max(0, 到期时刻 - CLOCK_MONOTONIC_FAST 秒数)` 计算。自然倒计时不会改变绝对到期时刻，重新收到通告则可能刷新它。不能把原始时长直接当作剩余秒数。[ifconfig 输出路径](https://github.com/opnsense/src/blob/stable/26.7/sbin/ifconfig/af_inet6.c#L337-L382)可能省略两种寿命，混合时也会把无限值转换后再格式化。对照结论限于本次镜像和样本。

## 复现要点

仅在上述断网一次性来宾执行，先核实设备名、未占用的测试地址和隔离链路。使用 sh，将 probe.c 复制到独立可执行目录。探针只读。下列地址和拓扑变更由实验管理员执行。

```sh
cc -Wall -Wextra -Werror -O2 -o probe probe.c
sample() {
    ./probe "$1" && ifconfig -L "$1" && ./probe "$1"
}
ifconfig vtnet1 inet6 2001:db8:2::1 prefixlen 64 alias
sysctl net.inet6.ip6.use_tempaddr=1
ifconfig vtnet1 inet6 accept_rtadv
rtsol vtnet1
ifconfig vtnet1 inet6 2001:db8:2::12 prefixlen 64 pltime 0 vltime 900 alias
ifconfig vtnet1 inet6 2001:db8:2::16 prefixlen 64 anycast alias
ifconfig vtnet1 inet6 2001:db8:2::18 prefixlen 64 pltime 400 alias
sysctl net.inet6.ip6.dad_count=14
ifconfig vtnet1 inet6 -no_dad
ifconfig vtnet1 inet6 2001:db8:2::14 prefixlen 64 alias
sample vtnet1
sysctl net.inet6.ip6.dad_count=1
```

若首次 RA 早于启用隐私地址，先确认仅为实验自动生成的普通 SLAAC 地址，移除此地址后重新执行 rtsol。本轮以此方式得到同前缀的两个地址。观察 DAD 完成后继续。

```sh
ifconfig vtnet1 inet6 2001:db8:2::19 prefixlen 64 pltime 180 vltime 4294967295 alias
ifconfig vtnet1 inet6 2001:db8:2::20 prefixlen 64 pltime 4 vltime 10 alias
for delay in 2 4 6; do
    sleep "$delay"
    ./probe vtnet1 2001:db8:2::20
    echo "rc=$?"
    ifconfig -L vtnet1 | grep '::20 '
done
ifconfig vtnet1 inet6 2001:db8:2::21 prefixlen 64 pltime 3 vltime 4294967295 alias
sleep 6
sample vtnet1
```

::20 消失后预期探针退出 1。不存在的接口也应失败。重查失败不能解释成正常的空地址集。以下另测重复与脱离，vtnet1 始终保留可达的通告源。

```sh
ifconfig vtnet2 up
ifconfig vtnet2 inet6 -ifdisabled -no_dad
jail -c name=v6peer path=/ persist vnet vnet.interface=vtnet3
jexec v6peer ifconfig vtnet3 up
jexec v6peer ifconfig vtnet3 inet6 -ifdisabled no_dad
jexec v6peer ifconfig vtnet3 inet6 2001:db8:33::3 prefixlen 64 alias
ifconfig vtnet2 inet6 2001:db8:33::3 prefixlen 64 alias
sleep 3
sample vtnet2
ifconfig vtnet2 inet6 2001:db8:33::3 -alias
ifconfig vtnet2 inet6 accept_rtadv
jexec v6peer sysctl net.inet6.ip6.forwarding=1
echo 'vtnet3:addr="2001:db8:44::":prefixlen#64:pltime#600:vltime#1200:maxinterval#10:mininterval#4:' >ra.conf
start_ra() {
    jexec v6peer rtadvd -c "$PWD/ra.conf" -C "$PWD/ra.sock" -p "$PWD/ra.pid" vtnet3
}
start_ra
```

用 `ndp -r` 和 `ndp -p` 核实两个通告源及地址稳定后执行 `sample vtnet2`。确认 v6peer 中只有本次启动的 rtadvd，然后执行 `jexec v6peer pkill -TERM -x rtadvd`。等通告源退出、前缀出现 D 标志后再次采集。执行 `start_ra`，待通告源恢复和 DAD 结束后复采。最后移除实验 jail 并销毁来宾。

## 证据边界

探针通过 getifaddrs 枚举，再用独立的 in6_ifreq 查询标志和寿命。调用之间地址可能消失、被重新添加或改变状态。探针的退出 0 仅说明这一轮调用成功，不能证明原子快照、接口就绪或公网可用。正式集成仍需在授权范围内核对设备身份、版本和地址变化，并在任一必要读取失败时报告不完整。未涉及 PPPoE 重建、映射写入或其他补丁版本。
