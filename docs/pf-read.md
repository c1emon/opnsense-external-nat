# PF 规则读取与迁移计划

**多 Anchor 共存版继续用系统 `/sbin/pfctl`。** 后续单独发版改用官方 Ports 的 libpfctl 读取规则。切换后删除插件内的文本读取和解析路径，以 Git 历史、测试和本文保留参考。两个版本均用 pfctl 校验和加载自有规则。共存版的发布不依赖下一版 OPNsense。

## 如何找到现有实现

| 基线 | 用途 |
| --- | --- |
| [v1.0.0](https://github.com/c1emon/opnsense-external-nat/releases/tag/v1.0.0) · `a038648` | 已发布的旧行为，仍要求绝对末位 |
| `29d003aa07a76638a66e257fb40aca8610ce737b` | [v1.0.1](https://github.com/c1emon/opnsense-external-nat/releases/tag/v1.0.1) [制品验收记录](m5a.md#101-草稿定向补验)，包含内联块相对通配修正和根名称清单完整性检查 |
| `84edcad` | [读取实验](../experiments/pf-read/README.md)与[五组测量](../experiments/pf-read/cache.md)。实验程序不随插件安装 |

在仓库根目录可直接查看旧代码和回归样例，无需切换分支。将来复用时，先对照共存版最终标签检查后续修订，并按目标系统重新核对 pfctl 输出。

```sh
base=29d003aa07a76638a66e257fb40aca8610ce737b
lib=net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat
git show "${base}:$lib/RuntimeReader.php"
git show "${base}:$lib/PfObservation.php"
git show "${base}:tests/local/anchor-coexistence.php"
git show "${base}:tests/local/anchor-conflicts.php"
```

## 共存版怎样取证

下表列出 `RuntimeReader` 的四个 PF 入口。命令参数均传给固定路径的 pfctl。名称空闲、专用规则为空、主表挂载消失分别取证。

| 入口 | 读取与调用方 | 判定边界 |
| --- | --- | --- |
| `nameAvailable()` | `-s Anchors`，管理页登记前检查 | 排除专用名和子路径被占用，无法单凭名称确认规则归属 |
| `anchor()` | 原生重载时由 `FirewallRegistration` 先查名称，存在时依次在 `-a external-nat` 下查 `-s Anchors`、`-Psn`、`-Psr` | 此时新主表尚未生成。仅此场景可将确认不存在的名称视为空。已有规则须完整归属且可重新挂载。每条命令限时 250 ms，避免长期占用原生过滤锁 |
| `pf()` | 每遍先用 `-si` 确认启用，再并发读取主表 `-Psn`、`-Psr` 和上述三份专用清单 | `PfObservation::sample()` 顺序执行两遍，共 12 次命令。用于运行核实、验空、分配、修复和撤销 |
| `mountAbsent()` | 维护及退役时每遍确认 PF 启用，并发查主表转换、过滤和根名称，连续读两遍 | 两遍稳定、两处调用及可见引用消失、专用名和子路径均不存在才通过 |

命令直接传参，固定 `LC_ALL=C`，并发排空输出和错误管道。超时、非零退出、标准错误或超限都不能解释为空。即使退出码为零，缺失的 Anchor 也可能在标准错误报告失败。PF 明确停用与取证不完整分开处理。

常规双读和挂载缺席核验通过 `PfObservation::lines()` 拒绝缺少末行换行符的非空清单。1.0.1 在登记及原生重载的 `nameAvailable()` 也执行此检查。成功读取的空清单仍可证明名称空闲。

### 从清单到业务判定

1. **稳定性与挂载**　`PfObservation` 按顺序和重复次数比较清单。不稳定的清单只保留两遍共有的正面证据，不能据此证明缺席。两处自有调用须唯一且位于对应尾部区域。保留独立调用、内联层级、路径、通配和后续 BINAT 的[挂载判据](design.md#4-pf-的生成和核对)。
2. **直接冲突**　`StaticAllocation`、`DynamicFollow` 和运行核实使用 `DnatConflict`。继续检查主表可见的直接转换，IPv6 Firewall 同时检查原入口和转换后目标。可能影响本项且无法解析的规则保留 Unknown。独立 Anchor 内部映射由管理员协调，Clear 不保证全局端口空闲。
3. **归属与清理**　`StaticAnchorRules::reconcile()` 用 `PfObservation::parse()` 和 `compare()` 核对端点身份、tag、tagged、label 及完整规则。陌生规则、歧义或子 Anchor 不能作为安全覆盖或清空的依据。父调用异常时，仅按原有条件核实专用规则并收缩。撤销自身规则后仍须按[生命周期要求](p8c.md)核清未决操作、Claim 和其他插件对 VIP 的引流。
4. **写入**　`StaticAnchor::load()` 在锁内将同一份输入先交给 `pfctl -a external-nat -nf -`，再交给 `-f -`。保留加载前停止检查、子进程继承锁和加载后读回。接口地址仍由 `external-nat-ifprobe` 读取。

## 后续版本怎样切换

以下为设计计划，当前实验探针只覆盖部分字段。目标是让 PHP 直接消费结构化规则，保留现有业务判定、Gateway API v1 和 SQLite v11。无需双后端选择、运行时自动回退、私有库或常驻服务。

1. **构建与平台**　独立的 `external-nat-pfread` 链接官方 libpfctl。更新插件依赖、辅助程序安装清单及构建检查。核实目标系统的实际动态链接、规则读取能力和请求数。[Ports](https://github.com/opnsense/ports/blob/07aae856053b/net/libpfctl/Makefile) 按 FreeBSD 版本选源码，同为 0.17 的 [15.1](https://github.com/freebsd/freebsd-src/blob/58777180c5b0f239c78fa9298aeb22c867e2cd00/lib/libpfctl/libpfctl.c) 和 [15.2](https://github.com/freebsd/freebsd-src/blob/26321b7ee3409dee08b704cac9e989353288496a/lib/libpfctl/libpfctl.c) 对 family ID 的缓存行为不同。优先核对 OPNsense 27.1 正式包，不能仅凭版本号认定已获得方案 E 的性能。
2. **采集**　覆盖上表四种场景。常规双读在一次进程内按序完成，PHP 不再重复双读。每遍用独立句柄并行查专用 RDR 和 Filter，按需查池，复核每个规则集前后的数量及 ticket。ticket 不能证明跨清单原子性。缓存仅限句柄内的 Netlink family ID，不能跨决策复用规则。
3. **解码与判断**　约束输出大小、字段类型和完整性。保留阶段、顺序、重复项、所属路径、相对层级、通配标志、匹配条件、规则修饰项、标签及影响判断的池成员。区分未查询、查询为空和查询失败。不能由单个目标投影推断完整规则。PHP 对结构化字段直接判断，排除计数器等易变统计量。读取失败、未知语义或证据不稳定时沿用原有保护。
4. **对照后切换**　在隔离环境以旧提交为参照，对比挂载、直接冲突、归属、清理和退役结论，覆盖首次注册时限、缺失名称、匿名块内外通配、异常池及重载期间变化。复验官方包的实际请求数和耗时。验证通过后移除旧读取代码，保留写入、接口探针、业务回归和历史样例。若官方依赖尚不满足要求，推迟切换。

## 证据范围

- [共存测试](../tests/README.md#多-anchor-共存定向复验)包含 `1e692a6` 的合成主表和 `66013eb` 的隔离安装包。后者验证真实 miniupnpd、原生重载和分端口 IPv4 新流，早于 `e53cb7c`。两者均不能替代最终草稿包的联合验收。
- [26.7.11p3 测量](../experiments/pf-read/cache.md)中，500 项双读 P50 为 A（系统 pfctl）80.58 ms、C（已安装的 Ports libpfctl 0.17 并行）93.37 ms、E（实验缓存库并行）67.44 ms。计时前对应 Netlink 发送数为 9,160、12,280、6,144。E 使用单独链接的实验库。测量止于读取和字段提取，未覆盖完整业务决策、HTTPS 或 27.1 正式包。
