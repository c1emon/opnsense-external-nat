# M5A 插件候选联合验收

2026-12-29，**最低方案限定通过**。配对 [Controller 8c9bd07 运行代码](../../external-nat-controller/docs/m5a.md)，仅在一次性隔离实验室验证。未发布。

**复审后变更**　后续的独立映射资格检查、未注册空库恢复和退役保护仅做本地验证。下列包摘要和实测结果只对应原候选。须另行授权并用新包复验相关设备路径及 Controller 交接。

复审后本地回归通过禁网 PHP 8.3 容器 109 次运行、P8C 命令行检查及 48 项 Web 测试。PF 和设备环境使用替身。调整后的 P4.3 来宾脚本仅做语法检查。后续结构复审补充空库回退确认、动态资格快照、控制台诊断与跨仓 Resume，用本地 SQLite、模拟 PF 和隔离测试程序回归，未扩大实机结论。

## 构建与参数

- 插件 49b1a8d，官方 plugins 79dbe8caaa0445850861a360923566638a10ec7f。OPNsense 26.7 CE Nano amd64 KVM，FreeBSD 15.1-RELEASE-p1。运行 scripts/release.sh build 1.0.0，通过 make check、打包、安装和 pkg 校验。使用原始 VerifiedBuild，隔离夹具适配版本及 VNET 后端，不替换包内资格文件。
- os-external-nat-1.0.0.pkg 的 SHA256 为 `bea8da971dffd63a862dc3e650c6ccdc5de19617601ca8ddffffea5679196e81`，导出后相符。Full 与本地授权分开核实，初始额度 0/0、无授权。实测 4/4，6 个 profiles。沿用 [P8B](p8b-device.md) 的单批 8、请求 16384 字节、读 10 秒、写 30 秒，默认额度仍为 0/0。100 条为压力样本，不承诺固定生产容量。
- Chrome 使用临时管理账号和指定设备公钥，Status、Mappings、Settings、Maintenance 均返回 200 并渲染，Status 加载设备数据。仅检查加载，管理变更由本机命令执行。详细页面操作及角色隔离沿用 [P7.8B](p7-8b-device.md)。

## 设备与交接

1. 真实 Controller HTTPS 写入。核对 PF、双栈 TCP/UDP 新流回显与反例。网关 WAN 客户端和 VNET 后端隔离，共有 34 条成功回显收据。协作阶段使用真实 LB v0.4.0 Manager 和 Reconciler，watchLB 内存 Store 替代 Incus，未重测 OVN。
2. 在线备份 revision 32，独立检查 40960 字节，准备的停用副本报告 installed=false。隔离写者，同版换包前后 compare-backup 均为 stateUnchanged=true。四条 rdr 保留。VM 接管后切换 IPv6 Firewall，紧急停用至 43，PF 空锚、六条新流阻断。解除后 Controller 恢复四项。
3. 停写者、断开测试 WAN，用 revision 56 新备份准备 57 停用副本。活动库紧急停用至 58，检查空锚，停 cron、configd，断管理回程。在过滤器和操作锁内核对无补记、无停用请求、两库停用且四条声明和逻辑版本一致，保留旧目录后换入 ready。再次停用至 59，清除旧观察与稳定证据至 60。恢复巡检与管理链路，Controller 观察到四项不可用。解除至 61，由 Controller 恢复，检查 Ready 和 PF 后接通隔离 WAN，四条授权流量成功，旧入口阻断。
4. 全局冻结后在两条受保护映射上永久退役，91 → 93。新流阻断，撤单后 96，空锚无风险。集群记录、Claim 和 Gateway 清零后停写者并撤销设备账号。移除调用点至 97，首次 RemovalUnconfirmed，两条 FIN_WAIT_2 仍引用旧锚。没有再次重载或强清连接。自然过期后两次 verify-uninstall 均为 localRemovalVerified=true，controllerHandoffVerified=false。后者须由集群侧独立证明。备份比对一致，仅卸载该包，确认包和专用锚消失、PF 启用、SQLite 保留。
5. 临时资源全部清理，常驻基线复核见 Controller 记录。本次仅验证同版本换包和同格式恢复。跨版本迁移、其他平台、生产容量及远程草稿制品均不在本次结论内。
