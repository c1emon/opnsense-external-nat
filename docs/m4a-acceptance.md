# M4A 插件验收记录

2026-12-28 · [联合验收与任务判定](../../external-nat-controller/docs/m4a-acceptance.md) · [路线图](../ROADMAP.md) · [设备要求](requirements.md)

**P5、P6 在单网关隔离范围限定通过。** OPNsense 26.7 CE Nano amd64 来宾使用 0.10.0 实验包，按场景开启资格。默认候选仍为 `Unsupported`，`profiles` 为空。本次不授予默认包 Full 资格，不证明生产、其他平台或其他版本可用。

## 资格矩阵

每行分别核对 TCP、UDP。基本组合共十项，附加共享能力只在指定行、指定协议和实验配置下有效。实际授权还要取设备资格、运行配置和本地策略的交集。

| 地址族与来源 | 模式 | 已验证的同一目标共享 | 设备证据 |
| --- | --- | --- | --- |
| IPv4 Static | DNAT | 仅 TCP 的 Addresses、Ports、Combined | [单入口](m4a1-device.md)、[多入口](m4a4-device.md)、[D04](m4a6-device.md) |
| IPv6 Static | DNAT | 未授予 | [双栈](m4a2-device.md)、[切换](m4a3-device.md) |
| IPv6 Direct | Firewall | 不参与共享 | [直连](m4a3-device.md)、[正式 LB](m4a6-lb.md) |
| IPv4 Dynamic | DNAT | 未授予，按每条声明判唯一 | [跟随](m4a5-h.md)、[综合](m4a6-lb.md) |
| IPv6 Dynamic | DNAT | TCP、UDP 各自仅 Addresses | [换址](m4a6-device.md)、[多址](m4a6-lb.md) |

Addresses 允许同端口多址，Ports 允许同址多端口，交叉组合必须独立具备 Combined。两项并存不能推导 Combined。同号 TCP 和 UDP 独立占用。未授予的组合不得从同版本包、其他模式或单入口测试推断。

## 执行路径复核

- DeviceCapabilities 与 StaticProfile 约束资格，StaticPolicy 和 DynamicPolicy 负责具体授权。StaticAllocation 处理逻辑准入，EndpointAllocation 处理实际入口，MappingAttempts 统一计数。未核清的入口继续占用额度。[D05、D06](m4a6-device.md)分别验证两种提交顺序下混合冲突隔离、逻辑上限 2 和实际上限 1 的等待与递补。
- StateStore 先取系统过滤器共享锁，再取插件互斥锁。StaticAnchor 向加载进程传递锁。MappingWithdrawal 负责收缩与确认，MappingRecovery 处理恢复，Reconciliation 重新仲裁。保留逐项回读，避免把某项加载完成当成整批成功。旧声明和真实规则分开核对。
- [重载修复](m4a5-r1-r4.md)后，[R5](m4a5-r5.md)在自主恢复期间核对双父级调用点与专用锚点，[D08、D09](m4a6-device.md)再覆盖重载、重启、锁忙及单项撤权。父级调用缺失时，子规则存在不足以确认生效。没有证明任意外部删改都能在没有系统重载的情况下自愈。
- 同步 apply 整批持锁。自主开放与修复约 3 秒的让锁检查不能作为同步请求时限。[D10](m4a6-device.md)跟踪下新建 1、2、8、4+4 项分别用时 1370、2316、8480、4268+4388 ms。八项加载八次，加载进程累计 61.25 ms，同步系统调用 120 次。两次八项删除各加载一次，用时 421、412 ms。P8 再分解采样、全量存取与同步成本，确定默认额度。当前数据不能归因，也不支持改变逐项确认边界。

## 版本与补测

[6d 包摘要](m4a6-device.md)和 [6e 包摘要](m4a6-lb.md)对应产品代码 `34bb672` 和夹具 `31aa108`，到 `898da52` 仅追加记录。协议采用 Controller `b2fe227` 的 [v1-d2](../../external-nat-controller/docs/gateway-api.md) 及其[共用样例](../../external-nat-controller/contracts/gateway/v1/examples/README.md)。使用新建 SQLite v10，不覆盖旧库迁移。

验收发现纯 Dynamic Update 只修改展示信息也会启动地址计时。修复 `d7609f9` 将 apply 入口的采样限定为含 Dynamic Create 或 Restore 的批次。独立事件和巡检照常采样。[回归用例](../tests/local/dynamic-execution.php)从无地址接纳开始，在出现地址时更新 owner，检查 Updated 且无后续重算。1 ms 后首次巡检，再过 59999 ms 仍等待，再过 1 ms 才开放。旧实现提前开放，修复后通过。

禁网 PHP 8.3 与 SQLite 全部 80 次本地测试通过，包含上述时序。PPPoE C 合成夹具在严格告警和地址、未定义行为检查下通过。采样分支与响应后重算标志可由本地时钟和执行器直接判定，未改动原生探针、PF 加载、系统钩子或锁协议。本次无需为该条件补跑来宾。修后包未上机，后续申请设备资格时应按实际构建重新验证。
