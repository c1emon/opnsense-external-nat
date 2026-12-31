# PF 结构化双读优化实测

2026-12-31 · [探针](pfread.c) · [测量脚本](bench.php) · [1,440 条原始样本](optimized.csv)

**建议保留按需查池、紧凑 JSON 和单进程双读的组合，继续作为实验方案。** 相比原单进程原型，四档耗时中位数下降 19% 至 32%。相比现行插件，0 和 10 项优势明显，100 项略快，500 项仍慢 38%。四个测量点不足以确定切换阈值。插件、接口探针和发布包均未改动。

## 同机同表双读耗时

每格为计入字段提取的 P50 / P95，单位 ms。A 为现行并发 pfctl，B 和 C 为原全查双进程、单进程。D 在 C 上按需查池。E 和 F 同时按需查池并压缩字段名，分别使用双进程、单进程。

| 映射数 | A 现行 | B 原双进程 | C 原单进程 | D 按需 | E 优化双进程 | F 优化单进程 |
|---:|---:|---:|---:|---:|---:|---:|
| 0 | 19.93 / 21.59 | 7.85 / 10.13 | 6.08 / 8.15 | 5.26 / 7.51 | 6.87 / 9.53 | 4.92 / 6.92 |
| 10 | 23.51 / 25.84 | 13.38 / 14.77 | 11.26 / 12.38 | 9.21 / 10.99 | 10.58 / 12.00 | 8.63 / 9.77 |
| 100 | 37.48 / 42.91 | 53.16 / 62.03 | 51.32 / 57.46 | 39.14 / 45.61 | 37.49 / 43.01 | 35.32 / 42.29 |
| 500 | 131.16 / 139.73 | 273.33 / 287.06 | 265.95 / 286.98 | 196.64 / 213.34 | 181.82 / 195.25 | 181.05 / 194.75 |

下表为两组各自的 P50 变化率，负数表示后者耗时减少。C 到 D 再到 F 逐步加入两项优化。E 与 F 单独比较进程数，不能叠加到 C 与 F 的差值上。

| 映射数 | C→D 查池 | D→F 编码 | E→F 进程 | C→F 合计 | A→F 对照 | 同轮 F 快于 A | 每次单读省去的池计数 / 原次数 |
|---:|---:|---:|---:|---:|---:|---:|---:|
| 0 | −13.5% | −6.4% | −28.4% | −19.1% | −75.3% | 60/60 | 22 / 42 |
| 10 | −18.2% | −6.3% | −18.4% | −23.4% | −63.3% | 60/60 | 52 / 102 |
| 100 | −23.7% | −9.8% | −5.8% | −31.2% | −5.8% | 50/60 | 322 / 642 |
| 500 | −26.1% | −7.9% | −0.4% | −31.9% | +38.0% | 2/60 | 1,522 / 3,042 |

- 500 项时，按需查池节省约 69 ms，紧凑编码再节省约 16 ms。单进程与优化双进程的中位数仅差 0.78 ms。同轮比较 F 只快了 28 次，F 减 E 的配对差中位数为 +0.57 ms，未观察到单进程在该档稳定获益。
- 100 项时 F 的 P95 只比 A 低 0.62 ms，CPU 时间中位数则低约 48%。500 项时 F 的 CPU 时间与 A 接近，实际等待时间仍多约 50 ms。A 并发取清单，F 顺序读取，当前测量无法将剩余差距全部归因于某个步骤。

## CPU 时间和载荷

CPU 为 PHP 与子进程每次双读合计的中位数，单位 ms。最后两列为两次读取的 JSON 总字节数。

| 映射数 | A | B | C | D | E | F | C 字节 | F 字节 |
|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 0 | 32.39 | 7.26 | 4.95 | 4.36 | 6.73 | 4.19 | 21,930 | 7,040 |
| 10 | 36.70 | 10.20 | 8.49 | 7.66 | 8.47 | 7.27 | 56,618–56,630 | 18,768–18,780 |
| 100 | 48.26 | 39.08 | 37.27 | 29.52 | 27.21 | 25.23 | 369,278 | 124,788 |
| 500 | 106.60 | 172.55 | 169.14 | 129.15 | 112.11 | 110.76 | 1,760,478 | 597,588 |

10 项第 8 轮起 B 至 F 的载荷分别减少 12 字节，轮内双读均一致，未定位具体字段。20 个样本的 PHP 自身 CPU 增量为零，子进程 CPU 均为正。所有样本均保留，耗时独立按单调时钟测量。

## 真实 PF 校验与重测

原生主表 96 条、[过滤规则内转换](translations.pf)、双栈、路由、地址池、匿名块、空及非空专用范围和子 Anchor 均做过全查对照。没有显式改端口的 rdr-to 和带 static-port 的 nat-to 都读到了目标。四档计时前逐字段核对通过，跳过的池在这些夹具中全部为空。500 项还将默认全查结果与 fbbc19f 的探针输出按字节比对，一致。

首次计时期间内核出现 `pf_step_into_anchor: anchor stack overflow on _1`，该批数据全部弃用。恢复原生主表后，将匿名块内的裸通配调用改为 `bench-children/*`，保持主表 14 条规则、9 个调用。路径语义测试与计时分开。六组全部重新预跑和测量，告警累计数在复测前后及清理后均为 35。这里不推断告警的唯一成因。复测后已核实专用范围为空，关闭并清理临时来宾。

## 本轮方法

沿用[首轮测量口径](performance.md)，在同一台临时 OPNsense 26.7 Nano amd64 来宾中重测基线。Incus astra/dev 的 lab-host 上运行 KVM，2 vCPU、2 GiB，QEMU 位于仅回环的网络命名空间。两张网卡各接独立受限用户网络。程序由 FreeBSD 15.1 头文件交叉编译，动态链接来宾自带 libpfctl 0.17。串口执行 PHP CLI。固定 [14 条主规则](main.pf)，每项 IPv4 TCP 映射在 external-nat 内产生一条 RDR 及一条过滤规则。

| 组 | 执行方式 | 各轮池查询 | 输出 |
|---|---|---|---|
| A | RuntimeReader 并发 pfctl，双读共 12 次 | 沿用系统行为 | 文本 |
| B | 两次 pfread full | 全查 | 对象 |
| C | 一次 pfread pair | 全查 | 对象 |
| D | 一次 pfread pair select | 按需 | 对象 |
| E | 两次 pfread full opt | 按需 | 紧凑 |
| F | 一次 pfread pair opt | 按需 | 紧凑 |

每档先做功能试跑。正式测量前重新加载夹具、核对数量及字段，热身 6 轮后测量 60 轮。按 6 种顺序轮换，各组分别在每个位置出现 10 次，轮内每种有向相邻组合也各出现 10 次。使用 hrtime 计时，getrusage 记录 PHP 与已回收子进程用户及系统 CPU 增量。先以同一 timeout 包装忙循环检查子进程计量。P50 取排序第 30 和 31 位均值，P95 取第 57 位。主指标覆盖双读、稳定性和夹具挂载检查、受管字段提取。比对预期结果、装载、打印等均在计时外。A 统计五份清单双读的字节，不含 -si，B 至 F 统计完整两份 JSON。

本轮只对比读取路径。A 使用正式挂载判据，B 至 F 使用夹具检查，还额外查询根名称和复核各阶段 ticket。结果不含业务冲突判定、写入和 API 请求。各阶段 ticket 不能保证全树原子性，所有方案都保留两轮独立读取。

## 查询和编码边界

- [内核规则头](https://github.com/opnsense/src/blob/26.7.11/sys/netpfil/pf/pf_nl.c#L588-L600)没有池成员数。[传统 nat、rdr 和 binat](https://github.com/opnsense/src/blob/26.7.11/sbin/pfctl/pfctl_parser.c#L1248-L1271)转换目标保存在 rdr 池。按需模式在阶段与传统动作一致时跳过 nat 池，rt 为零时跳过路由池，AFTO 保留三池查询。过滤规则始终查询 nat 和 rdr 两个池，即使没有端口和池选项。只跳过相应计数请求，其他池照常逐个读取成员。
- 未查询的池输出 null，已查且为空输出 []。这两种值不可互换。按需模式用于比较有效动作的采集成本，不能单独提供所有物理池为空的证明。完整模式依然保留。正式应用前需分别处理挂载、专用范围归属和清理证明的完整性要求。
- 紧凑 JSON 每份快照写一次 columns，按相同顺序写每条规则的值。地址池成员仍保留键名。PHP 严格比较两份解码结果，校验列名和行长度，重建每条规则的全部键值，以上成本均计入。单进程每轮独立打开、关闭 PF，重新读状态和所有计数，不复用快照。
- [verify-opt.php](verify-opt.php) 在计时外用两次完整读取夹住按需和紧凑读取，核对所有字段。每处 null 都必须能对应到完整读取中的空数组且符合该池的跳过条件。实际规则发生变化或省掉了非空池时检查失败。

## 在一次性隔离来宾复测

按[读取实验](README.md)准备环境与对应版本探针。下列步骤会替换来宾主规则，仅用于允许销毁的双网卡实验机。先对照原生主表与合成夹具，再测量。每档的输出列沿用[原始测量格式](performance.md#在一次性来宾复测)。

```sh
set -eu
export ENAT_DISPOSABLE_LAB=1
install -m 0500 /mnt/pfread /tmp/pfread
php /mnt/compare.php main
php /mnt/verify-opt.php main
pfctl -nf /mnt/translations.pf
pfctl -f /mnt/translations.pf
php /mnt/verify-opt.php translations
for f in features pools; do
    pfctl -f "/mnt/$f.pf"
    php /mnt/compare.php "$f"
    php /mnt/verify-opt.php main
done
pfctl -f /mnt/main.pf
php /mnt/compare.php empty
php /mnt/verify-opt.php full
pfctl -a peer -f /mnt/peer.pf
pfctl -a external-nat -f /mnt/owned.pf
php /mnt/compare.php owned
php /mnt/verify-opt.php full
echo 'block all' | pfctl -a external-nat/sub/deep -f -
php /mnt/compare.php child
php /mnt/verify-opt.php full
pfctl -a external-nat/sub/deep -f /dev/null
pfctl -a peer -f /dev/null
for mode in opt-smoke opt-measure; do
    for n in 0 10 100 500; do
        php /mnt/bench.php fixture "$n" > /tmp/owned.pf
        test "$(wc -l </tmp/owned.pf)" -eq $((2*n))
        pfctl -a external-nat -nf /tmp/owned.pf
        pfctl -a external-nat -f /tmp/owned.pf
        test "$(pfctl -a external-nat -Psn | wc -l)" -eq "$n"
        test "$(pfctl -a external-nat -Psr | wc -l)" -eq "$n"
        php /mnt/verify-opt.php full
        php -d memory_limit=256M /mnt/bench.php "$mode" "$n" > "/tmp/$mode-$n.csv"
    done
done
pfctl -a external-nat -f /dev/null
php /mnt/compare.php empty
```
