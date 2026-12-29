# M5A 插件候选联合验收

2026-12-29，**原候选在一次性隔离实验室按最低方案限定通过，未发布。** 配对 [Controller 8c9bd07](../../external-nat-controller/docs/m5a.md)。仅覆盖同版换包和同格式恢复，未验证跨版本迁移、其他平台、生产容量或远程草稿制品。

## 候选基线

插件 `49b1a8d`，OPNsense 26.7 CE Nano amd64 KVM，FreeBSD 15.1-RELEASE-p1。使用 `scripts/release.sh build 1.0.0` 构建并核对安装包，保留原始 VerifiedBuild。`os-external-nat-1.0.0.pkg` 的 SHA256 为 `bea8da971dffd63a862dc3e650c6ccdc5de19617601ca8ddffffea5679196e81`。

核对 Full、初始无授权和额度 0/0。实测额度 4/4、六个 profiles，沿用 [P8B](p8b-device.md) 单批 8 项、16384 字节、读 10 秒、写 30 秒。四个管理页面加载成功，变更由本机命令执行，角色与页面操作见 [P7](p7.md)。

## 核心流程

1. Controller 经真实 HTTPS 写入，核对 PF、双栈 TCP/UDP 新流和阻断反例。LB v0.4.0 使用真实 Manager 和 Reconciler，watchLB 内存 Store 替代 Incus，未重测 OVN。
2. 按 [P8C](p8c.md) 独立检查在线备份和停用副本，隔离写者，同版换包前后比较状态和规则。VM 接管后切换 IPv6 Firewall，紧急停用，核实空锚与新流阻断，再解除并由 Controller 恢复。
3. 停写、断测试 WAN、备份并准备停用副本。停用活动库、验空，停 cron、configd 并断管理回程。双锁内确认两库已停用、声明与版本一致、无补记和停用请求，保留旧目录再换库。重新停用并清除旧观察和稳定证据。恢复巡检与管理，先确认不可用，再解除并核实 Ready 和 PF，最后接通隔离 WAN 验证新旧入口。
4. 冻结后带保护退役，验证新流阻断，撤单验空。集群侧独立核清 Claim、Gateway 和交接后停写、撤账号、移除调用点。首次 RemovalUnconfirmed，等待旧状态自然过期后两次核实 localRemovalVerified。设备不能证明 controllerHandoffVerified。比对备份后仅卸载插件，确认 PF 启用、专用锚消失、SQLite 保留，清理临时资源。

## 修复待验

独立映射资格、未注册空库恢复、退役保护、空库回退确认、动态资格快照、控制台诊断与跨仓 Resume 的后续修复仅有本地回归。PF 和设备使用替身，调整后的 P4.3 来宾脚本仅检查语法。原包摘要和实测结果不覆盖修复，须另行授权，用新包复验相关设备路径及 Controller 交接。
