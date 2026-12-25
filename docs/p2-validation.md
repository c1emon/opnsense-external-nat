# P2 静态 IPv4 TCP DNAT 隔离验证

2026-12-25 · [P2.1](p21-validation.md) · [复验方法](../tests/p2/README.md) · [路线图](../ROADMAP.md)

从插件 `a97c70c` 开始，使用 Controller `4e349b9` 的 v1-d2 契约与样例。开始时 Controller HEAD 为 `ac9024a`，共用目录和 gateway-api.md 无差异。所有包均保持 Unsupported。正式客户端仅可复查 capabilities。

外层为本机 Colima 的无网络 Ubuntu 24.04 arm64 容器，未挂宿主目录。内层 QEMU TCG 运行官方 OPNsense 26.7 CE Nano amd64，镜像续传后核对完整 SHA-256 通过。三张网卡均为独立受限用户网络。源码经只读光盘送入来宾。使用 stable/26.7 的 Mk 与 Templates，每个阶段执行 make check、make package、pkg add 和 pkg check -s。首次显式建库、启用挂载、管理员重载后验空。后续包沿用同一台可销毁来宾的 v5 库。

## P2.2 能力与查询 · 0.4.1

- 本地 PHP 8.3 验证 MVC 能力和接口返回、严格过滤、地址去重、断链、双采样变化、授权不可读和本机清单不可读。MVC 使用替身，无 HTTPS 或原生 ACL 结论。
- 来宾 lab22 使用已安装脚本。空规则枚举为空，切换 lan 后先得到 NotReady，授权扩大后列出 192.168.1.1。切回 wan，列出 DHCP 10.0.2.15 和两个附加地址 10.40.0.2、10.40.0.3。双额度为零仍可查询。
- check-association 逐 ID 对照三个决策，预检前后版本与声明不变。显式允许的目标若为另一接口本机地址，check 与 Create 都拒绝，未登记声明。
- 两位独立审查者复核后，补测首次存在、第二次绑定消失时保留 Unknown。重新构包安装后再跑 lab22，额外将运行中的 10.50.0.10 临时加到 LAN，observe 触发 Stopped 和 PF 撤净，移除实验地址后显式删除并验空。

## P2.3 声明生命周期 · 0.4.2

- 本地模拟验证严格 metadata、不可变字段优先、丢响应、断链保留 IP、换址不跟随、设备改绑后换版、Stopped 可改展示且不开放、Deleting 拒绝 Update。
- 来宾 lab23 丢弃首次创建回执，按原 baseRevision 和持久身份核对，原版本重发返回 RevisionConflict。更新、保留和清空展示信息后，映射版本、入口版本与成功时间不变，实际加载次数仍为首次创建的一次。
- 移除 10.40.0.2 后 Paused、Missing，保留的 10.40.0.3 未被借用。重新加入原址后独立操作重新登记尝试，mappingVersion 不变，endpointVersion 增大，PF 为 Match。撤权后更新展示保留停止。重复删除推进 revision，mappingVersion 为 null，effects 仅含 RevisionAdvanced 与 WithdrawalVerified。
- 两位独立审查者指出设备采集失败时可能仅凭 PF 匹配误报完整。修正后注入来宾辅助程序失败，保留 Active 和原规则，运行结论 Unknown、coverage.runtime 为 false，恢复采集后继续完成整轮测试。
- 本阶段收到 Controller `57be50b` 的 v1-d2 勘误。正式文档及后续测试已切换到该提交。apply 在接收时记录旧逻辑版本，只有 Accepted 使用新版本。共用 apply-versions 样例及 Failed、Unknown 错带新版本的反例用于校验测试断言，Restore 仍属 P4。

## P2.4 冲突与双额度 · 0.4.3

- 本地和来宾分别验证外部和内部端点竞争，首次竞争三项全拒。反序提交 c、b、a，逻辑额度 2、实际额度 1，a 成功，b 接纳但没有实际版本，c 被拒。a 和 b 使用不同外部 IP 的同一端口。提高实际额度后两个存量可同时运行，降额不驱逐。
- 混合删除 a 并新增 c。b 在 c 前，原批次结束时 PF 为空，c 等待。释放操作锁后再按当前事实重算，b 获得新的入口版本。来宾还验证管理员收紧规则后单独重算，停止 a、开放 b。模拟设备另验新项排序靠前、非法候选不参与竞争、管理员 DNAT 冲突和手动重试不重算。
- 两位独立审查者提出零入口状态更新及重算故障问题。等待项按最新事实更新原因，入口证据不足时仍执行可确认的本机目标保护，独立重算采集失败明确报错。
- 修正后在来宾重跑 unit24 和 lab24。撤去等待中的 10.40.0.3 时转 Paused，原址重新可用但额度仍满时回到 Active / CapacityExceeded，仍无实际版本。最终两轮均验空。
