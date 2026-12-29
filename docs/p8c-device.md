# P8C 单网关隔离生命周期复验

2026-12-29 · [操作手册](p8c.md) · [P8B 批次中间副本](p8b-device.md)

**限定通过。** 代码 670cb43，OPNsense 26.7 CE Nano amd64 隔离 KVM，4 vCPU、4 GiB、8 GiB 系统盘。默认插件仍为 Unsupported。沿用 [M4A.4](m4a4-device.md) 镜像摘要和官方 plugins 版本，解压前本地和来宾宿主均核对镜像，核对只读测试介质。使用 [P8B](../tests/p8b/README.md) 的双包构建方法和 tick 检查，两版 0.10.0 均 make check、make package、安装并核对 pkg，业务阶段用 M4A.6 实验资格。临时 LAN 与 WAN 隔离，均无外网路由。

## 复验边界

- [P8A.1 设备夹具](../tests/p8a1/device.md) plain 模式，静态 IPv4 TCP 单条，双额度 1/1。通过本机 MappingService 及临时夹具发出业务操作，使用真实 SQLite、原生 cron、PF、pkg 和 root 控制台。不连接真实 Controller、LB 或 Claim，实验中原写者是唯一 CLI 夹具，交接确认只针对该夹具。
- WAN 10.40.0.1 → 10.40.0.2:20000 → VNET 10.92.0.40:30000。创建后、同版本换包后、显式 Restore 后共 3 条新连接收到唯一标记，收据端口和顺序相符。初始阻断探针未正确识别 Go 超时类型，改用限定 2 秒的独立 TCP 建连和路由、邻居、PF、收据交叉复核。初始、紧急停用后、历史恢复后、解除后未 Restore、退役后、去挂载等待期、卸载后及重装后共 8 个阻断点均未建连，无额外收据。未强制清除存量连接。
- 本地 106 次禁网 PHP 回归及额外控制台烟测通过。覆盖锁冲突、拒绝覆盖、路径和库格式异常、历史 Pending/confirming、删除意图、动态地址缓存失效、未完成交接、同名调用点、重载回执不确定与加载后复核。独立审查后修复了嵌套工作目录污染原备份、注册关闭后不明归属重载、把本机清理误报为集群交接完成的问题。

## 设备结果

| 操作 | 观测 |
|---|---|
| 活动库备份 | revision 5、映射版本 3。40960 字节，重新校验和逻辑比对通过。拒绝覆盖同一目录，拒绝活动时卸载检查 |
| 同版本换包 | pkg add -f 及 pkg check -s 通过，原生 tick 仍在。revision 5、Active、版本 3 和全部逻辑状态不变 |
| 准备恢复 | 从 revision 5 生成 revision 6 的独立停用副本，installed=false。活动库仍与原备份一致 |
| 隔离换库 | 紧急停用至 revision 7，空锚且无风险。停止 cron，断开临时 WAN，原写者停止提交。一次性脚本在过滤器锁和操作锁下复核空锚、无补记、无新停用请求、两库同一映射及版本、均已停用，保留旧目录后换入 ready |
| 历史库启动 | revision 6、Stopped、withdraw=1。重新停用至 8 后 withdraw=0，清除旧观察证据至 9，巡检后确认空锚。原始备份 5 与保留目录 7 均仍可读。恢复 cron 和隔离 WAN |
| 显式恢复 | 解除后 revision 10，仍为 Stopped，未开放。显式 Restore 返回 Accepted，revision 13、Active、版本 11，独立运行核实及新连接通过 |
| 永久退役 | revision 15，1 条 Stopped、空锚。卸载检查拒绝。同版本再次换包，退役状态与备份相同。Restore 返回 Rejected，未改变 revision |
| 完成清理 | 原写者 Delete 成功，revision 18，声明、事件和孤儿均为空。未解绑仍拒绝卸载检查，缺全局重载确认参数也遭拒绝 |
| 去挂载 | 提交至 revision 19，注册关闭、授权和共享清空、额度归零。首次命令未能确认最终结果。主规则两类调用点均已消失，子锚规则和子级均为空，但名称仍存在，一条旧 TCP 状态为 FIN_WAIT_2 并引用锚点。verify-uninstall 持续拒绝，状态自然过期后名称消失，复验通过。未重复重载，未强制清状态 |
| 卸载与重装 | 临卸载前复查 localRemovalVerified=true、controllerHandoffVerified=false，备份并比对。pkg 删除计划仅该包。删除后 105 个包路径均已消失，cron 和两类调用点、专用名称均无残留，PF 启用。SQLite 保留 revision 19、retiring=1、register_anchors=0。重装同包再次完整比对，拒绝重新注册。复核后再次卸载，包与 cron、PF 无残留 |

不证明跨版本升级、历史整机或原生 XML 回退、双栈动态恢复、真实集群交接、物理故障或绕过流程直接 pkg delete 的安全性。CLI 仅准备停用副本，不自动替换活动库。未通过浏览器复验卸载后的菜单缓存，包路径检查只证明文件移除。后续正式包和真实 Controller 组合由 M5A 验收。

收尾已确认正常关机，清理本轮临时磁盘、介质、备份、程序和网络命名空间。常驻 K3s Ready，LB 1/1，lab-hold 保持 10.90.0.40 Confirmed Protected，一个监听，回显 lab-A，双族转发关闭。
