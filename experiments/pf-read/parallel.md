# 专用 RDR 与 Filter 并行读取

2026-12-31 · [C 探针](pfread.c) · [测量脚本](bench.php) · [正式样本](parallel.csv) · [分阶段样本](profile.csv)

**并行缩短了大表的双读时间，同时增加了 CPU 消耗。** 500 项时，串行原型 F 到并行 G 的耗时中位数下降 21.9%，CPU 时间上升 17.3%。与现行并发 pfctl 相比，G 在 100 项快 21.7%，在 500 项仍慢 7.3%。建议保留串行对照，继续将并行作为实验选项。仅凭本轮四个测量点不设自动切换阈值。

## 正式对照

各组使用同机同表的 60 个样本，每格为双读总耗时 P50 / P95，单位 ms。百分比比较两组 P50，负值表示 G 用时更少。

| 映射数 | A 现行 pfctl | F 串行 libpfctl | G 并行 libpfctl | G 对 F | G 对 A |
|---:|---:|---:|---:|---:|---:|
| 0 | 20.20 / 21.92 | 5.60 / 7.91 | 5.74 / 8.41 | +2.47% | −71.60% |
| 10 | 22.87 / 24.61 | 8.65 / 10.94 | 8.24 / 9.79 | −4.75% | −63.97% |
| 100 | 37.98 / 40.92 | 36.29 / 38.72 | 29.74 / 31.20 | −18.05% | −21.69% |
| 500 | 133.86 / 146.49 | 183.85 / 198.15 | 143.58 / 151.13 | −21.90% | +7.26% |

| 映射数 | CPU P50，A / F / G，ms | 同轮 G 快于 F | 同轮 G 快于 A | 同轮 G 减 F 的中位数，ms |
|---:|---:|---:|---:|---:|
| 0 | 33.34 / 5.08 / 6.03 | 20/60 | 60/60 | +0.34 |
| 10 | 37.40 / 7.20 / 7.61 | 51/60 | 60/60 | −0.39 |
| 100 | 48.55 / 25.76 / 29.90 | 53/60 | 60/60 | −6.19 |
| 500 | 107.12 / 113.55 / 133.21 | 59/60 | 6/60 | −37.76 |

500 项时，G 的 CPU 时间在 60 轮中均高于 F，中位数比 A 高 24.4%。F、G 在正式测量中各档的快照字节数均相同。500 项双读为 597,574 字节，A 的五份清单双读为 269,064 字节，不含 PF 状态。现行路径与原型的检查范围有差异，原型额外读取根名称、复核各阶段 ticket，但只检查夹具挂载。耗时结果不代表生产请求吞吐或端到端可达性。

## 时间花在哪里

另取每档每组 30 个带计时的样本。下表为每次双读的中位数，单位 ms。专用范围含线程开销和输出合并。

| 映射数 | 总耗时 F / G | 主表 F / G | 专用范围 F / G | 专用 RDR F / G | 专用 Filter F / G |
|---:|---:|---:|---:|---:|---:|
| 0 | 5.16 / 5.45 | 2.18 / 2.33 | 0.36 / 0.45 | 0.07 / 0.06 | 0.07 / 0.09 |
| 10 | 8.69 / 8.08 | 2.27 / 2.35 | 3.30 / 2.70 | 1.57 / 2.06 | 1.48 / 2.20 |
| 100 | 36.02 / 29.84 | 2.28 / 2.31 | 28.41 / 22.31 | 14.30 / 21.42 | 13.75 / 21.62 |
| 500 | 189.38 / 147.23 | 6.79 / 6.88 | 166.73 / 124.52 | 84.57 / 122.68 | 81.52 / 122.48 |

500 项时，逐轮计算 G 减 F 的差，中位数分别为总耗时 −40.53 ms、专用范围 −40.19 ms。两条读取路径的实际重叠可由计时下界验证。逐轮用 G 的 RDR 与 Filter 时长之和减去覆盖两者的专用范围时长，下界的中位数为 120.25 ms。并行后单独看 RDR 用时增长 45%，Filter 增长 50%，因此总耗时没有减半。

| 500 项分解，双读 P50，ms | F | G |
|---|---:|---:|
| RDR 获取规则 | 29.53 | 45.69 |
| RDR 查询池计数及成员 | 49.03 | 61.24 |
| Filter 获取规则 | 29.08 | 49.77 |
| Filter 查询池计数及成员 | 47.22 | 56.32 |
| PHP 取回探针结果，包含上述读取 | 178.55 | 136.17 |
| PHP 拆分和解码 | 8.85 | 8.82 |
| PHP 比较和重建 | 2.08 | 2.06 |
| PHP 提取业务字段 | 0.20 | 0.20 |

G 中逐样本合计规则与池调用，RDR 中位数为 107.23 ms，Filter 为 105.98 ms，两者大量重叠。PHP 取回结果后的处理仅从 11.15 ms 变为 11.07 ms。若继续优化，值得优先分解逐条查询成本。本轮未直接测量内核锁、调度等待或 A 内部的同类调用，无法将剩余差距归因于特定资源争用。

## 校验与限制

- 来宾 FreeBSD 15.1-RELEASE-p1、PHP 8.5.8、libpfctl 0.17。启动早期控制台出现一次 templates 生成失败提示，后续主表加载成功，原生 96 条规则比对通过。未诊断该启动提示。测量使用重新装载的合成规则。
- 缺少专用名称时并行读失败。空表、仅 RDR、仅 Filter、双栈混合、专用子 Anchor 均核对了旧版探针、F 与 G 的完整输出。四档各在预跑和测量前用两次 F 夹住 G 逐字节比较，另与全查模式核对。没有新增 Anchor 栈溢出告警。测试后验空、关机并清理临时来宾。
- 保留全部样本。正式组 6 次 PHP 自身 CPU 增量为零，子进程均为正。分阶段组空表第 2 轮 F 的子进程 CPU 增量为零。耗时使用独立的单调时钟。
- 500 项分阶段组第 1 轮 F 比 G 多 12 字节，其余 29 轮两组均为 597,562 字节。每次独立双读均通过一致性检查。前后保存的快照显示根名称清单中少了 `_pf`，两次读取合计恰差 12 字节。没有保留每轮快照，无法直接确认变化时点。仅作敏感性检查，去掉首对后专用范围 P50 为 167.10 / 124.49 ms，方向一致。
- 限定本次双核、单台临时来宾、固定主表和等量 RDR / Filter。没有覆盖并发重载、生产补丁版本或其他负载。沿用[按需查池的证据边界](optimized.md)，未改变插件运行路径和清理条件。

## 方法与复测

沿用[上一轮的隔离环境和 14 条主规则](optimized.md)，Incus astra/dev 的 lab-host 内一次性 KVM 来宾，OPNsense 26.7 Nano amd64、2 vCPU、2 GiB。每项固定生成一条 IPv4 TCP RDR 和一条 Filter。每轮双读的两次快照始终串行，各自打开 PF、查询启用状态与清单、核对规则集 ticket、关闭 PF。F、G 各启动一个探针进程，沿用按需查池和紧凑 JSON。

- A 调用插件原有 RuntimeReader，每遍先检查状态，再并发读取五份清单。
- F 在主线程依次读主表、专用 NAT、RDR、BINAT、SCRUB、Filter。
- G 读完专用 NAT 后，新线程用独立的 libpfctl 句柄读取专用 Filter，主线程读取专用 RDR、BINAT 和 SCRUB。Filter 的规则行先写入内存流，等待线程结束后按串行顺序合并，并校验全局数量上限。线程创建、额外句柄及合并都计入。两组均使用同一个链接 pthread 的可执行文件。

[正式耗时](parallel.csv)以完整读取、双读一致性和挂载检查、提取业务字段为界。每档热身 6 轮，随后 A/F/G 的全部 6 种顺序各跑 10 次。P50 取中间两值平均，P95 取升序第 57 个值。CPU 是每次 PHP 父进程与已回收子进程用户及系统时间合计的中位数。加载规则和与期望值比对均在计时外。

[分阶段耗时](profile.csv)单独运行，F/G 热身 6 轮，再轮换先后次序测量 30 轮。C 用 CLOCK_MONOTONIC，PHP 用 hrtime。每行汇总两遍读数，包含计时开销。额外计时行在总耗时截止后解析，不计入快照字节数。两份 CSV 的前八列沿用[初版定义](performance.md#在一次性来宾复测)。

| 追加列，单位 ns | 边界 |
|---|---|
| capture_ns | PHP 准备命令到取回全部输出并回收探针 |
| split_decode_ns、compare_rebuild_ns、extract_ns | 拆分和解码、比较并还原规则及检查挂载、提取受管字段。与 capture_ns 合计等于 total_ns |
| pre_ns、main_ns、owned_ns、flush_ns | 探针打开、状态和名称及表头，主表，专用范围，收尾关闭与刷新。四项均包含在 capture_ns 中 |
| rdr_ns、filter_ns | 专用范围内各自的 listing 函数，包括计数与 ticket 复核。G 两项可重叠。线程管理、额外打开和合并由 owned_ns 覆盖 |
| rdr_rule_ns、filter_rule_ns | 各自逐条获取规则的 libpfctl 调用耗时，已包含在对应 listing 内 |
| rdr_pool_ns、filter_pool_ns | 各自查询池计数和成员的 libpfctl 调用耗时，已包含在对应 listing 内 |

规则或池的调用耗时含库内处理、内核响应和可能的调度等待，不能单独量化内核 CPU。listing 剩余部分还包括计数复查、字段转换、编码和输出。stdout 在读取途中就可能刷新，flush_ns 仅涵盖末尾收尾。单阶段的中位数不能直接相加还原整轮中位数。

以下命令只用于可销毁的隔离 OPNsense 双网卡来宾，会替换实验主规则。按 [README](README.md) 准备介质并确认专用名称未使用，先检查串并行输出，再运行两轮不同口径的计时。

```sh
set -eu
export ENAT_DISPOSABLE_LAB=1
install -m 0500 /mnt/pfread /tmp/pfread
php /mnt/compare.php main
check_pair() {
    /tmp/pfread pair opt > /tmp/serial.json
    /tmp/pfread pair parallel > /tmp/parallel.json
    /tmp/pfread pair opt > /tmp/after.json
    cmp /tmp/serial.json /tmp/parallel.json
    cmp /tmp/serial.json /tmp/after.json
    test "$(wc -l < /tmp/parallel.json)" -eq 2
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
    case "$1" in
        smoke|measure) ;;
        *) exit 2 ;;
    esac
    for n in 0 10 100 500; do
        php /mnt/bench.php fixture "$n" > /tmp/owned.pf
        test "$(wc -l </tmp/owned.pf)" -eq $((2*n))
        pfctl -a external-nat -nf /tmp/owned.pf
        pfctl -a external-nat -f /tmp/owned.pf
        test "$(pfctl -a external-nat -Psn | wc -l)" -eq "$n"
        test "$(pfctl -a external-nat -Psr | wc -l)" -eq "$n"
        php /mnt/verify-opt.php full
        check_pair
        for run in par profile; do
            php -d memory_limit=256M /mnt/bench.php "$run-$1" "$n" > "/tmp/$run-$1-$n.csv"
            echo "OK $run $1 $n"
        done
    done
    pfctl -a external-nat -f /dev/null
    php /mnt/compare.php empty
}
benchmark smoke
benchmark measure
```
