# P2.1 授权与存储隔离验证

2026-12-25 · 0.4.0 · [本地命令](design.md#p2-本地管理命令) · [后续范围](../ROADMAP.md#p2-本地授权与声明管理)

插件从 `ed489a2` 开始实施。对照 Controller `4e349b9` 的 Gateway API v1-d2。复验期间 Controller 推进至 `50d65c4`，核对共用契约、样例和网关文档无变化。测试只读 Controller 的 create-delete 样例，在设备侧构造第二个独立入口。未使用正式 Controller 发起请求。兼容等级保持 `Unsupported`。

## 环境与结果

- 外层为本地 Colima 的 Ubuntu 24.04 arm64 容器，运行时网络为 none，无宿主目录挂载。内层 QEMU TCG amd64，两张网卡均为 restrict=on，没有端口转发。OPNsense 26.7 CE Nano 镜像已核对官方 SHA-256。来宾控制台设置实验 WAN vtnet1 静态地址 10.40.0.2/24，内核保留该地址及原 DHCP 地址。只验证静态地址路径。
- 采用官方 plugins stable/26.7 的 Mk 与 Templates。来宾 make check、make package、pkg add、pkg check -s 通过。全新 SQLite v5 初始化为 wan、双额度零、挂载关闭、无规则。管理员单独启用挂载并执行一次主防火墙重载，确认 Anchor 为空。
- 最终包 `net/external-nat/work/pkg/os-external-nat-0.4.0.pkg` 仅留本地，SHA-256 为 `fefdde4428e1a2f90aa6e34f0d819eafc0c8e82d9ed91ea380d526a7c9bef40f`。宿主导出包与来宾摘要一致，包内 25 个 src 文件与工作树逐字节相符。
- 外层 PHP 8.3 语法检查及[策略与存储测试](../tests/p21/policy.php)通过。来宾重复执行通过。覆盖默认值、私网和共享地址分类、CIDR 和端口边界、跨规则配对拒绝、转义重复键、禁用规则中的非法组合、锁竞争、过期提交、带声明换接口拒绝、零尝试声明、异常偏差、旧版本拒读。用临时 SQLite trigger 中断声明写入，核对配置和声明一同回滚。

[来宾测试](../tests/p21/lab.php)每轮在空库业务状态下创建 8443→443、8444→444 两对实际规则，目标均为 10.50.0.10。双额度降至零并禁用第一条规则，重叠授权仍有效，历史记录不变。预检禁用最后一条匹配规则，仅列 m-a，两个实际入口均保留。

| 场景 | 核实结果 |
| --- | --- |
| load | 注入一次实际加载调用失败。新配置与 Stopped、LocalDenied 及待撤销登记已落库，仍有两对实际规则，响应列出 m-a 风险。独立 CLI 重试只撤 m-a，m-b 完整保留 |
| reads | 撤权事务提交后连续两次注入读库异常。操作未报告成功，锁内缩减 PF 后仅余 m-b。新实例仍能看到 m-a 待撤销，重试核清 |
| drift | 仅改写 m-b 的实际目标到 10.50.0.11。无登记任务时手动重试未修改 PF 或版本。正式撤权 m-a 时同步处理 m-b 偏差，保留改写目标和 Verified 证据 |

load 和 reads 均确认原成功时间保留，授权重新放宽没有重开。三轮均撤空规则、按 ID 删除声明并验空。最终 revision 56，双额度零，规则为空，接口读取返回 LocalDenied。非法配置和过期预检退出码均为 2，版本不变。

## 复验步骤

仅在上述可销毁来宾中运行。vtnet1 的实验 MAC 为 52:54:00:00:77:01。通过只读介质把 net、tests/p21、Mk、Templates 和从 Controller 复制的 contracts/gateway/v1/examples 放入来宾构建目录。以下命令从该目录执行，要求没有旧库、没有名称冲突或待应用草稿，WAN 已就绪。

```sh
set -e
export ENAT_DISPOSABLE_LAB=1
export ENAT_EXAMPLES="$PWD/contracts/gateway/v1/examples"
php tests/p21/policy.php
(cd net/external-nat && make check && make package && pkg add work/pkg/os-external-nat-0.4.0.pkg)
pkg check -s os-external-nat
admin=/usr/local/opnsense/scripts/external-nat/admin.php
php "$admin" initialize-new
php "$admin" enable-anchors 0
configctl filter reload
php "$admin" inspect-anchors
for mode in load reads drift; do php tests/p21/lab.php "$mode"; done
```

**证据边界**　本轮覆盖控制台、插件服务、SQLite 和真实来宾 PF 规则读回。未复验 HTTPS、ACL、实际新连接、跨重启恢复或联合验收。当前仅支持实验静态 WAN 执行，仍按外部端口保守排他。全接口本机地址核实、完整查询、metadata、容量排序和释放后重算分别由 P2.2–P2.4 处理。不得接入真实网关。
