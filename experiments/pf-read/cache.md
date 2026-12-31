# 缓存 PF Netlink family ID 的五组实测

2026-12-31 · [探针](pfread.c) · [计时脚本](bench.php) · [首轮](cache.csv) · [复测](cache-repeat.csv) · [实际请求](netlink.jsonl)

**缓存加并行在本次四档里均快于现行 pfctl。** 500 项时，完整双读耗时中位数由 80.58 ms 降至 67.44 ms，CPU 时间下降 14.70%。相比同样并行但未缓存的 C，E 减少约一半的 Netlink 消息，耗时下降 27.77%。空表下缓存串行 D 最快。

## 对照条件

Incus astra/dev 的 lab-host 内一次性 KVM 来宾，2 vCPU、2 GiB。QEMU 所在网络命名空间只有回环，两张网卡分别接入受限用户网络。串口管理，介质只读。用核验过的 26.7 Nano 镜像离线升级，来宾用内置受信证书核验 26.7.11 的 base、kernel 以及离线软件仓库。首次解包时只读光盘占用了 /mnt，卸载后重新安装 base 成功。重启后核对核心包 26.7.11p3、已安装与运行中的内核及用户态 FreeBSD 15.1-RELEASE-p8、PHP 8.5.14、Ports libpfctl 0.17。

| 组 | 每次双读 | family ID | 专用 Anchor |
|---|---|---|---|
| A | 插件 RuntimeReader 启动 12 个系统 pfctl | 每进程 1 次 | 每遍并发读清单 |
| B | pfread pair opt | 每个 PF 请求前查询 | 串行 |
| C | pfread pair parallel | 每个 PF 请求前查询 | RDR 与 Filter 并行 |
| D | cached pair opt | 每句柄 1 次 | 串行 |
| E | cached pair parallel | 每句柄 1 次 | RDR 与 Filter 并行 |

所有组都先完成第一遍再开始第二遍。B 至 E 保留相同的紧凑 JSON、按需查池、ticket 前后复核和独立双读。A 采用正式挂载判据，B 至 E 使用夹具判据且额外读取根名称。性能覆盖到提取受管字段，未包括冲突判定、写入或 HTTPS。新旧内核之间还有软件包及运行负载差异，不能将与[旧版实验](parallel.md)之间的全部变化归因于[26.7.9 起只读 GETRULE 使用共享锁](https://github.com/opnsense/src/commit/2094cf0f141c30d18fb5a970686d2956b19893ae)。

## 五组耗时

表格合并两轮，每档每组 120 条样本。每格为 P50 / P95，单位 ms。合并后 P50 取第 60、61 个值的均值，P95 取第 114 个值。单轮分别用第 30、31 个值的均值和第 57 个值。

| 映射数 | A 现行 pfctl | B 未缓存串行 | C 未缓存并行 | D 缓存串行 | E 缓存并行 |
|---:|---:|---:|---:|---:|---:|
| 0 | 19.92 / 21.63 | 5.36 / 7.67 | 5.67 / 8.18 | 3.94 / 6.63 | 4.28 / 6.37 |
| 10 | 21.73 / 30.52 | 8.55 / 9.81 | 7.14 / 8.82 | 5.76 / 6.96 | 5.40 / 6.53 |
| 100 | 28.81 / 31.42 | 37.16 / 39.85 | 20.84 / 23.10 | 22.40 / 24.18 | 15.05 / 16.57 |
| 500 | 80.58 / 85.51 | 176.71 / 193.07 | 93.37 / 103.81 | 113.85 / 122.89 | 67.44 / 73.18 |

下表为各组 P50 的变化率，负值表示后者用时减少。两轮内分别按同一映射数、同一轮次配对，统计后者总耗时更短的次数。

| 映射数 | B→D 串行加缓存 | C→E 并行加缓存 | D→E 缓存后并行 | A→E 总体 | E 快于 A | E 快于 D |
|---:|---:|---:|---:|---:|---:|---:|
| 0 | −26.42% | −24.57% | +8.56% | −78.52% | 120/120 | 33/120 |
| 10 | −32.62% | −24.32% | −6.27% | −75.15% | 120/120 | 81/120 |
| 100 | −39.71% | −27.79% | −32.83% | −47.76% | 120/120 | 117/120 |
| 500 | −35.58% | −27.77% | −40.76% | −16.30% | 120/120 | 119/120 |

### CPU 时间

PHP 与已回收子进程的用户和系统 CPU 时间之和，按样本求和后取中位数，单位 ms。

| 映射数 | A | B | C | D | E |
|---:|---:|---:|---:|---:|---:|
| 0 | 32.54 | 4.33 | 4.65 | 4.25 | 4.46 |
| 10 | 34.76 | 6.47 | 7.09 | 5.64 | 6.16 |
| 100 | 45.50 | 26.02 | 25.18 | 17.47 | 18.78 |
| 500 | 90.22 | 109.35 | 105.02 | 70.79 | 76.96 |

500 项时 E 较 C 的 CPU 时间下降 26.72%，较 A 下降 14.70%，较 D 增加 8.73%。缓存串行版 D 耗用的 CPU 最少，但该档等待时间比 A 高 41.29%。建议优先保留 E 作为后续读取实验的候选，D 作为串行对照。当前数据没有显示需要引入按规模切换或自写 Netlink 批处理。

### 复测与限制

- 10 项时 A 首轮最后 5 次耗时为 42.98–58.88 ms，首轮 P95 为 44.92 ms。为检查结论稳定性，在同一台来宾完整重复全部五组和四档测量，复测该档 P95 为 23.01 ms。保留全部 2,400 条样本，未确定尖峰原因。两轮分别有 43、48 次 PHP 自身 CPU 增量为零，子进程 CPU 均为正。
- 500 项时 A 与 E 首轮 P50 分别为 79.96、66.72 ms，复测为 81.13、68.02 ms。E 分别降低 16.55% 和 16.15%。C 对应 93.04、93.67 ms。两轮各自热身，来自同一台虚拟机。
- 原生主表 94 条规则已对照。未注册时缓存并行探针读取失败。14 条主规则、9 个调用的夹具覆盖空表、仅 RDR、仅 Filter、双栈混合和专用子 Anchor。每档测量前另做完整池读取对照，逐字节核对 B、C、D、E 两份快照并用 B 再读一次。每次计时均通过双读一致性和字段预期检查。四次装载序列结束后均验空。未出现 Anchor 栈溢出告警。
- 固定 IPv4 TCP 夹具每项一条 RDR 和一条 Filter。未测并发重载、长期吞吐、真实租约、HTTPS、生产业务或其他补丁版本。按需跳过的池仍输出 null，结构化路径尚未实现正式业务冲突、归属和退役判据。本实验未改动正式插件和系统库。

## 实际发送的 Netlink 请求

下表取计时前的记录，每个数都是一次完整双读的发送总量，包含主表、状态、名称和计数复查。计时前后各测 20 组，均通过交叉检查。真实基准路径中成功的 sendto 调用数与分类重放的 Generic Netlink 发送数、消息数一致，每次发送一条消息。[逐命令计数与各进程总数](netlink.jsonl)中 `16/3` 表示控制族 GETFAMILY，本机的 PF 族编号为 19。族编号应从内核解析。

| 映射 | A | B | C | D | E |
|---:|---:|---:|---:|---:|---:|
| 0 | 160 | 280 | 280 | 142 | 144 |
| 10 | 340 | 520 | 520 | 262 | 264 |
| 100 | 1,960 | 2,680 | 2,680 | 1,342 | 1,344 |
| 500 | 9,160 | 12,280 | 12,280 | 6,142 | 6,144 |

计时前 500 项的各类消息分解如下。除 GETFAMILY 外，B 至 E 每个 PF 命令的请求数均相同。

| 命令 | A | B / C 各自 | D | E |
|---|---:|---:|---:|---:|
| GETFAMILY | 12 | 6,140 | 2 | 4 |
| GETRULES 阶段元数据 | 24 | 44 | 44 | 44 |
| GETRULE 单条规则 | 2,028 | 2,028 | 2,028 | 2,028 |
| GET_ADDRS 池计数 | 6,084 | 3,040 | 3,040 | 3,040 |
| GET_ADDR 池成员 | 1,008 | 1,008 | 1,008 | 1,008 |
| GET_STATUS | 2 | 2 | 2 | 2 |
| GET_RULESETS 和 GET_RULESET 合计 | 2 | 18 | 18 | 18 |

- A 每次 pfctl 启动查一次 family ID，双读共 12 次。每条规则都查三个池的数量。B 至 E 沿用[按需查池方案](optimized.md)，保留规则集前后计数与 ticket 复核。
- B、C 每发一条 PF 请求就先发一条控制族查询。D、E 在打开句柄时解析一次 family ID。D 每遍一个句柄，E 每遍两个句柄。不存在跨快照的 PF 规则缓存。实际计数与 [Ports 对应源码](https://github.com/freebsd/freebsd-src/blob/58777180c5b0f239c78fa9298aeb22c867e2cd00/lib/libpfctl/libpfctl.c#L1710-L1734) 和[系统版按句柄查询](https://github.com/opnsense/src/blob/26.7.11/lib/libpfctl/libpfctl.c#L74-L92)相符。
- 在本轮固定夹具下，每增加一项映射，A 增加 18 条消息，B、C 增加 24 条，D、E 增加 12 条。空表仍有固定开销。此前按映射推算的 9,000、12,000、6,000 次对应 500 项减去空表的差值。

[计时后的 20 组计数](netlink-repeat.jsonl)显示 A 各档不变，B 至 E 的 GET_RULESET 均由 10 条变为 8 条，B、C 的 GETFAMILY 各相应减少 2 条。500 项时 A 到 E 分别发送 9,160、12,276、12,276、6,140 和 6,142 条。两批计数中 C 到 E 的差值分别为 6,136 和 6,134，均全部来自 GETFAMILY。池计数和池成员请求未变。

首轮 500 项从第 35 轮起，B 至 E 的双读载荷一起从 597,574 降到 597,562 字节，复测维持后者。各档每轮四组的载荷长度均一致。前后计数差与根名称枚举减少一项相符，未对每个计时样本记录名称。复测 500 项第 46 轮多组耗时波动，样本全部保留。空表的 E 相对 C 的 CPU 变化方向两轮不一致。

## 如何复测

只使用允许销毁的双网卡来宾。以下夹具会替换来宾主规则。用 [README](README.md) 的方式准备 /mnt/lib、PHP 脚本、PF 夹具。复测时还需放入 [counts.sh](counts.sh)、[count.php](count.php) 及下述两个程序和两个共享库。先在隔离环境装好目标版本，确认没有使用 external-nat 名称。

### 编译输入

B、C 使用系统已安装的 Ports libpfctl 0.17。D、E 用同一个 pfread.o，单独链接上游[按句柄缓存的改动](https://github.com/opnsense/src/commit/55fd3a82cf3ede48e53645e477ddf6d4af5461b9)。不写系统库目录，不替换 /sbin/pfctl。源码和开发文件用以下版本。

| 编译输入 | SHA256 |
|---|---|
| [Ports libpfctl-15.1_4.tar.gz](https://github.com/opnsense/ports/blob/26.7.11/net/libpfctl/distinfo#L8-L9) | `d0b081ac561eeb90b803ef3da6bd1482650009b4fee5afd297cddebcc7bc163b` |
| [缓存版 libpfctl.c](https://github.com/opnsense/src/blob/55fd3a82cf3ede48e53645e477ddf6d4af5461b9/lib/libpfctl/libpfctl.c)，保存为 cached.c | `d274787fb17ef0da7eabf2abcab538b849462545924ae2aa8ec08cba4d08a3e9` |

本轮与[前次实验](parallel.md)相同，使用 FreeBSD 15.1-RELEASE 的 sysroot 和 Clang、LLD 交叉编译。两个版本共用 Ports 头文件，B、C 在来宾中动态链接安装包，D、E 加载独立编译的缓存版。此比较包含构建工具链可能造成的差异。以下是具备开发文件的 FreeBSD 主机上的等效编译参考。

```sh
cc -O2 -Wall -Wextra -Werror -pthread -Ilibpfctl -c pfread.c
cc -pthread pfread.o -L/usr/local/lib -lpfctl -o pfread
cc -O2 -fPIC -shared -Ilibpfctl -Wl,-soname,cached.so.0 -o cached.so.0 cached.c -lnv
cc -pthread pfread.o ./cached.so.0 -Wl,-rpath,/tmp/fam-private -o cached
cc -O2 -Wall -Wextra -Werror -fPIC -shared -o netcount.so netcount.c
```

### 测量与计数

正式计时使用 [bench.php](bench.php) 的 cache-measure。每档跑 10 轮热身再测 60 轮。每 10 轮各组出现在每个位置各两次，每个有序相邻组合各两次。使用与[上轮](parallel.md)相同的双读总耗时、CPU 和 P95 定义，字段提取计入，预期业务字段对照和装载不计入。所有正式耗时样本均在未加载计数库、未开启系统调用跟踪时取得。

[计数脚本](counts.sh)在相同夹具上另做两遍独立检查，每次计数每档每组各一次完整双读。

1. 用 ktrace 只跟踪系统调用，包含 bench.php count 启动的所有目标子进程。kdump 统计指定进程名的成功 sendto 返回，核对目标 PID 数。A 沿用实际的并发读取。
2. [count.php](count.php) 使用 [netcount.c](netcount.c) 编译的计数库，逐个执行对应的读取命令。它只对成功发送的 Generic Netlink 消息统计 family 和命令号，不记录消息正文。A 将 12 条命令依次执行，C、E 保留探针内部线程。核对两次观察到的发送次数，分类只来自第二遍。请求数代表发出的消息，不能据此给出每条消息的内核执行时间。

```sh
set -eu
export ENAT_DISPOSABLE_LAB=1
test "$(pkg query %v opnsense)" = 26.7.11p3
test "$(uname -r)" = 15.1-RELEASE-p8
test "$(pkg query %v libpfctl)" = 0.17
install -d -m 0700 /tmp/fam-private
install -m 0500 /mnt/cached.so.0 /tmp/fam-private/
install -m 0500 /mnt/cached /mnt/pfread /tmp/
ldd /tmp/pfread
ldd /tmp/cached
php /mnt/compare.php main
if /tmp/cached pair parallel >/dev/null 2>/tmp/expected; then exit 1; fi
check_pair() {
    /tmp/pfread pair opt >/tmp/B
    /tmp/pfread pair parallel >/tmp/C
    /tmp/cached pair opt >/tmp/D
    /tmp/cached pair parallel >/tmp/E
    /tmp/pfread pair opt >/tmp/after
    for f in C D E after; do cmp /tmp/B "/tmp/$f"; done
    test "$(wc -l < /tmp/B)" -eq 2
}
pfctl -nf /mnt/main.pf
pfctl -f /mnt/main.pf
php /mnt/compare.php empty
check_pair
for type in rdr pass both; do
    case "$type" in
        both) cp /mnt/owned.pf /tmp/check.pf ;;
        *) grep "^$type " /mnt/owned.pf > /tmp/check.pf ;;
    esac
    pfctl -a external-nat -f /tmp/check.pf
    check_pair
    echo "OK $type"
done
php /mnt/verify-opt.php full
echo 'block all' | pfctl -a external-nat/sub/deep -f -
php /mnt/compare.php child
check_pair
pfctl -a external-nat/sub/deep -f /dev/null
pfctl -a external-nat -f /dev/null
php /mnt/compare.php empty
benchmark() {
    case "$1" in smoke|measure|counts) ;; *) exit 2 ;; esac
    for n in 0 10 100 500; do
        php /mnt/bench.php fixture "$n" > /tmp/owned.pf
        test "$(wc -l </tmp/owned.pf)" -eq $((2*n))
        pfctl -a external-nat -nf /tmp/owned.pf
        pfctl -a external-nat -f /tmp/owned.pf
        test "$(pfctl -a external-nat -Psn | wc -l)" -eq "$n"
        test "$(pfctl -a external-nat -Psr | wc -l)" -eq "$n"
        php /mnt/verify-opt.php full
        check_pair
        if test "$1" = counts; then
            sh /mnt/counts.sh "$n" > "/tmp/$1-$n.csv"
        else
            php -d memory_limit=256M /mnt/bench.php "cache-$1" "$n" > "/tmp/$1-$n.csv"
        fi
        echo "OK $1 $n"
    done
    pfctl -a external-nat -f /dev/null
    php /mnt/compare.php empty
    cat /tmp/$1-0.csv /tmp/$1-10.csv /tmp/$1-100.csv /tmp/$1-500.csv > /tmp/$1.csv
    wc -l /tmp/$1.csv
    sha256 /tmp/$1.csv
    dmesg | grep -c 'anchor stack overflow' || true
}
benchmark smoke
benchmark counts
cp /tmp/counts.csv /tmp/netlink.jsonl
benchmark measure
cp /tmp/measure.csv /tmp/first.csv
benchmark measure
cp /tmp/measure.csv /tmp/repeat.csv
benchmark counts
cp /tmp/counts.csv /tmp/netlink-repeat.jsonl
```
