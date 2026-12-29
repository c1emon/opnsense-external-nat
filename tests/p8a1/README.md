# P8A.1 本地性能采样

从插件仓库根目录执行。复用[本地回归](../README.md)的 PHP 8.3 CLI 镜像及相邻 Controller 样例，工具不下载依赖。宿主机需 jq。**仅供断网容器模拟，禁止复制到网关。** 项目目录以只读方式挂载。

```sh
p8_sample() {
    docker run --rm --pull=never --network none --read-only --tmpfs /tmp:rw,nosuid,nodev \
      --cap-drop ALL --security-opt no-new-privileges \
      -v "$PWD/net:/work/net:ro" -v "$PWD/tests:/work/tests:ro" \
      -v "$(cd ../external-nat-controller/contracts/gateway/v1/examples && pwd -P):/examples:ro" \
      -e ENAT_EXAMPLES=/examples -w /work \
      php@sha256:b81219eb5ea552160b50778b391694647dd49b75436365358052e1cbb01359a6 sh "tests/p8a1/$@"
}
samples=$(mktemp)
p8_sample matrix.sh > "$samples" && jq -sr -f tests/p8a1/summary.jq "$samples"
```

只使用命令成功结束的完整样本。结果文件是逐行 JSON，保留在宿主临时目录，读完可删除。矩阵中 500 项的准备时间较长。只复核一组时可执行以下命令。

```sh
p8_sample run.sh plain 0 8 static
p8_sample run.sh trace 0 8 dynamic | jq '.operations.create'
p8_sample run.sh trace 10 2 mixed | jq '.operations.inspect'
```

完整矩阵的场景、存量和批量必须与 [summary.jq](summary.jq) 的 expected 一致。调整矩阵时同步更新两处。单组采样直接查看 JSON，额外修复场景单独统计。累计对照见 [P8A.6](../../docs/p8a6.md)。

## 口径

- [单次运行](run.sh)在 /tmp 建立独立副本，每次启动新 PHP 进程并使用新 SQLite。plain 只测操作边界和回复回调，trace 在副本里用 [PHP token](instrument.php) 为指定函数包裹 try/finally。找不到唯一测量点即退出。两种模式使用[相同的业务校验](workload.php)，失败时不输出该样本。禁止把计时改动打入安装包。
- 参数依次是模式、预置声明数 0～500、单批项数 1～8 和场景 static、dynamic 或 mixed。混合场景从第 0 项起按 Dynamic、Static 交替，存量和新增连续编号。使用同一 IPv4 TCP 地址及不同的外部、目标端口。含 Dynamic 时预先巡检并推进模拟单调时钟 60 秒，计时内时钟保持不动。测的是地址已就绪时的执行成本。
- 按顺序测 check、create、update、capabilities、status、interfaces、observe、inspect、delete。check 时为原存量，create 完成后增加一批，update 只变更展示信息，删除后核对原存量记录和模拟规则。查询分别走 Snapshot、InterfaceQuery 或 dispatch，巡检直接走 inspectCycle。每次检查和操作共用进程内缓存，固定顺序下的首次类加载也可能计时。设置、预置、请求构造、断言及输出不计入操作时长。
- [结果](profile.php)按操作输出 elapsedNs。经 dispatch 的操作另记 replyNs，从操作开始到回复回调入口。两者之差包括回调和后续工作，不能直接当作重算时长。trace 中以 afterReply. 开头的函数在回调后进入，跨越回调的 dispatch 计入整段。
- stages 的 calls、totalNs、selfNs、maxNs 分别为次数、含子调用总时长、扣除已测子调用的总时长和单次最长时长。父子 totalNs 有重叠，selfNs 仍含未单列工作和计时开销。lock.callback 只计成功取得插件锁至回调结束的部分，不含开关锁。sqlite.commit 只计 saveMappings 的 COMMIT 调用。模拟加载与采样计数不等于原生命令次数。
- [矩阵](matrix.sh)每组连续运行三次 plain 和一次 trace。[汇总](summary.jq)各操作及 createReply 取前三次中位数，单位毫秒。末六列取 trace 的创建阶段次数，合并回调前后，依次为 SQLite 提交、映射集读取、接口 current、模拟 PF 读取、模拟 PF 加载、rebind。elapsedNs 不含 HTTP、configd、真实 PF 或磁盘同步时延，不作设备容量结论。

[P8A.4](../../docs/p8a4.md) 单项修复对照可在上面函数的 docker run 参数中增加 `-e P8A1_REPAIR=1`，执行 `p8_sample run.sh trace 50 8 static | jq '.operations.repair'`。仅在巡检后、删除前移除最后一对模拟规则并计量 rebind。普通矩阵不设置该变量。

[本地基线](../../docs/p8a1.md) · [隔离设备测量](device.md) · [调用链](../../docs/p8a1-paths.md)

[P8A.5](../../docs/p8a5.md) 增加 RuntimeHint::get 和 RuntimeHint::set 探针。下列命令按操作查看提示读写及设备读取次数。可将相同的 probes.php 放入 11848af 的临时测试副本对照。计数指方法调用，不能代替系统调用或写盘次数。

```sh
p8_sample run.sh trace 10 2 dynamic | jq '.operations | {observe,inspect} | map_values(.stages | with_entries(select(.key | test("RuntimeHint::|StaticAnchor::read|InterfaceFacts::current|Reconciliation::rebind"))) | map_values(.calls))'
```
