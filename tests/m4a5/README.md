# M4A.5 隔离复验

## 5g 固定后端

仅限新建的隔离 OPNsense 26.7 Nano amd64 来宾，按 [M4A](../../docs/m4a-acceptance.md#介质和资格边界)核实来源和空态，使用只读介质传入文件。vtnet0、vtnet1、vtnet2 分别连接受限管理网、隔离 WAN 和后端回程，MAC 依次为 `52:54:00:00:77:00`、`:01`、`:02`。每个步骤在来宾串口单独运行。期间不连接 Controller。宿主另按[新流观察](../../../external-nat-controller/experiments/m4a5/README.md)核对下一跳、精确的 rdr/pass 对、全新源端口和后端收据。以下是复验方法，结果另记。

将已核对来源的 Mk、Templates、仓库 net（不含 work）、tests/m4a2/wan.php、tests/m4a3/{backend.sh,echo.php}、tests/support/common.php 和 tests/m4a5 置于同一可写的临时构建根目录。

自主观察先查原生规则和 `d pf`，再执行查询。`live` 只列匹配的入口，缺项仍须核对原生规则，验空只认 `pf-console empty`。诊断不持有 worker 锁，只有 race 用例暂时阻止巡检插入。配置经服务提交并按需重算，主动 inspect 和配置重算不能归入自主收敛。

```sh
export ENAT_DISPOSABLE_LAB=1
sh tests/m4a5/build.sh
sh tests/m4a5/backend.sh
d() { php tests/m4a5/device.php "$@"; }
d status
d pf
```

[构建脚本](build.sh)仅在 lab/ 副本替换 [VerifiedBuild.php](VerifiedBuild.php)，分别记录两个 0.10.0 包的 SHA-256，安装默认候选并验空后切换实验包。归档证据应区分两个包。[R5](../../docs/m4a-acceptance.md#原生锁与恢复) 后，构建脚本在两次安装后分别等待巡检 worker 共享锁，最多 15 秒，持锁验空一次。超时或验空失败即停止。重启后先核对版本、地址、路由，恢复环境变量和工作目录。确认原 jail 及收据文件已随临时环境释放后才能重建后端。PPPoE 来宾改用 [PPPoE 后端](pppoe/backend.sh)。

| CLI 编号 | 入口 | 目标 |
| --- | --- | --- |
| a / b | Dynamic TCP / UDP，10.40.0.2 或 .3 的 56301 | 10.92.0.40 同协议 56301 |
| c / d | Dynamic TCP / UDP，3ffe:6e61:7404::2 和 ::3 的 56301 | 3ffe:6e61:7403::40 同协议 56301 |
| e | Dynamic TCP，仅 10.40.0.2 的 56302 | 同 a |
| s | Static TCP，10.40.0.2 的 56303，仅 mixed | 同 a |

`d facts` 输出设备、链路、逐族绑定可信度和范围内地址。地址为 `null` 表示未知，`[]` 表示范围内无可用地址。索引和实例号另查原生 ifprobe。`d pf` 在锁内读取 SQLite 和专用 PF，不启动巡检。`d interfaces` 和 `d observe` 可使已有证据失效，observe 还可撤销入口。要证明自主操作，先用宿主及 `d pf` 观察，再查这些接口。手工 `d inspect` 发起一次实际巡检，不足以证明网络事件或定时任务已触发。失败时保留返回码，单独记录事实与 PF。

1. **空集与稳定复用**。后端就绪后先在内核移除 .2，保留 fd40::2。执行 `d configure`、`d apply abcd`。查四条空声明。恢复 .2/24，加入 ::2/64，核对稳定期内外的规则与新流。稳定满 60 秒后还需可信采样。再 `d apply e`，验证已稳定的 .2 立即复用。
2. **换址、逐映射歧义**。在保留 .2 时额外加入 .3/32，检查 a/b 歧义、e 保留。移除 .3，检查 a/b 从恢复唯一时重等。另测已稳定 .2 失址后连续多轮巡检为空，再恢复 .2，首次复核即可换版重建。保持网卡不变，分别做 .2 → .3 → .2 和 .2 → 尚未稳定的 .3 → .2，回到 .2 后均须重新等待 60 秒。核对原逻辑版本、baseRevision 与每次新端点版本。按[换址判据](../../docs/m4a-acceptance.md#实际换址的撤销时序)分别记录撤净前后的旧址新流和实际目标。固定后端不验证真实 LB 的 Claim 保护及交接。
3. **IPv6 多址**。额外加入 ::3，核对 c/d 各自两个入口。移除其中一个地址并确认撤净，再恢复原址。有效稳定证据仍在时，首次采样复核通过即可换版重建，另一地址的版本和成功时间不变。仅保留 ::2、切至仅 ::3 再切回仅 ::2 时须重新计时。可用 `d configure narrow` 将 IPv6 限制为 ::3，`d configure full` 恢复。无映射时可用 `d configure single` 关闭共享核对多址等待。
4. **改绑**。仅静态 XML 初始配置可执行 `d bind2` 切换逻辑 WAN 到未分配的 vtnet2，再 `d bind1` 恢复。此命令只改 XML，地址、链路、路由和 PF 均须独立核实。保持原地址可达以检查旧网卡入口已撤销。
5. **混合额度**。删净前序映射（如 `d delete abcde`）。.2 已稳定且唯一时执行 `d configure mixed`、`d apply sb`，额度 2/1。应为 b 开放、s 等待，`d apply c` 因逻辑额度不足被拒。执行 `d delete b`，核对 s 晋级与实收，最后 `d delete s`。
6. **删除与恢复**。用 `d race a` 在创建回执后、旧重算前交给第二个服务实例删除，复核无残留。再用 `d apply a` 检查同 ID 重建。对重启案例单独核对启动恢复、端点与 PF 及收据。核对撤销回执、无旧流量后 `d delete a`（如仍存在）、`d pf`、`d clear`，最后从宿主验空。竞态步骤只覆盖上述交错，不能据此断言其他崩溃点已测试。

## 5h 正式 LB

使用全新一次性来宾，按 [PPPoE 步骤](pppoe/README.md)转换并重启，vtnet1 上使用 pppoe0。vtnet0 管理地址为 192.168.1.1:443，临时节点 10.91.0.10 经 192.168.1.2 回程。vtnet2 的 IPv4、IPv6 下一跳分别为 10.51.0.1、fd51::1。

执行 `ENAT_DISPOSABLE_LAB=1 php tests/m4a5/lb.php setup`，再执行 `configctl webgui restart`。用本轮 CA、证书指纹及 opnsense.internal 主机名验证 TLS，仅授权 Read 和 Write，临时凭据不得打印或归档。只允许 Controller 写入映射，四条 Dynamic 声明、六个端点，仅 IPv6 启用 Addresses。撤销验空后执行 `ENAT_DISPOSABLE_LAB=1 php tests/m4a5/lb.php clear`，核实临时账户与授权已清除，再销毁来宾。
