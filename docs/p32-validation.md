# P3.2 原生调度与变化提示

基于 P3.1 的 9cdefcd。0.5.2 继续使用新建 SQLite v6、Gateway API v1-d2 和 Unsupported，未进行 M2 或真实设备验证。实验拓扑沿用 [P3.1](p31-validation.md)，另建全新 Nano 来宾，通过只读 ISO 传入修正后的插件、测试与 Controller 样例。本轮使用 QEMU USB 大容量存储只读挂载 ISO，以避开早前 SATA 换盘超时。

## 调度与观察

- early 清除旧易失提示。启动或巡检通过操作锁核清存储、停撤和删除后才允许独立重算。正常运行中每次扩展仍须重验实际条件。
- newwanip 的 inet 事件、主规则生成和启动发出固定 configctl 分离请求。生成不重放 PF。每分钟由 autocron 补查。一个非阻塞工作锁合并同时请求，工作期间的新提示保留至下一轮。异常重查一次，仍失败时告警并等待后续巡检。
- 本地 admin.php status 的 inspection 输出 ready、最近 checkedAt 和 failure。status 不调用 PF。observe 与巡检比较 revision、接口事实、本机地址、运行结果、风险和冲突。局部接口或 check 查询共享对应摘要。变化后再恢复仍产生新标记，不能可靠比较时返回 null。采样时间不进摘要。易失提示丢失不丢失 SQLite 中的限制。

## 验证范围

在无网络 Linux root 容器运行 P2.1 策略、P2 全部 unit 与 P3 本地脚本。独立审查后修正了局部与完整采样交错、PF 不可读时旧标记继续有效、零声明观察、启动锁读取失败及易失缓存截断。inspection.php 使用真实 SQLite 和设备替身，覆盖启动禁开、无变化时不加载、候选变化恢复、局部读取、故障失效与自动停撤。

来宾原生 make check、make package、pkg add、pkg check -s 通过。启动全新实验库并由实验管理员协调挂载，configctl cron restart 后确认每分钟执行 configctl -d external-nat inspect。lab32.php 核实固定动作未改变版本、原成功时间与变化标记。去掉实验别名后仅轮询 SQLite，确认 Paused、撤销已核清及实际 Anchor 为空。恢复别名后确认同一声明以新实际版本成功并存在对应 PF 规则。首次测试已观察到上述结果，随后清理发生锁忙。核实剩余一项 Active 后独立清理并验空，修正测试仅在清理时等待 worker。

修正后重跑 lab32 全流程退出 0，inspect-anchors 空且无风险，两项使用量均为 0。来宾证据覆盖分钟巡检与固定动作，不单独归因于每种事件通知，也不代表 Controller 验收。
