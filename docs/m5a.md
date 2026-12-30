# M5A 插件候选联合验收

2026-12-29，**原候选在一次性隔离实验室按最低方案限定通过。** 配对 [Controller 8c9bd07](https://github.com/c1emon/external-nat-controller/blob/main/docs/m5a.md)。12 月 29 日仅覆盖同版换包和同格式恢复，当时未验证跨版本迁移、其他平台、生产容量或远程草稿制品。草稿实测见[最终制品定向补验](#最终制品定向补验)。

## 候选基线

插件 `49b1a8d`，OPNsense 26.7 CE Nano amd64 KVM，FreeBSD 15.1-RELEASE-p1。使用 `scripts/release.sh build 1.0.0` 构建并核对安装包，保留原始 VerifiedBuild。`os-external-nat-1.0.0.pkg` 的 SHA256 为 `bea8da971dffd63a862dc3e650c6ccdc5de19617601ca8ddffffea5679196e81`。

核对 Full、初始无授权和额度 0/0。实测额度 4/4、六个 profiles，沿用 [P8B](p8b-device.md) 单批 8 项、16384 字节、读 10 秒、写 30 秒。四个管理页面加载成功，变更由本机命令执行，角色与页面操作见 [P7](p7.md)。

## 核心流程

1. Controller 经真实 HTTPS 写入，核对 PF、双栈 TCP/UDP 新流和阻断反例。LB v0.4.0 使用真实 Manager 和 Reconciler，watchLB 内存 Store 替代 Incus，未重测 OVN。
2. 按 [P8C](p8c.md) 独立检查在线备份和停用副本，隔离写者，同版换包前后比较状态和规则。VM 接管后切换 IPv6 Firewall，紧急停用，核实空锚与新流阻断，再解除并由 Controller 恢复。
3. 停写、断测试 WAN、备份并准备停用副本。停用活动库、验空，停 cron、configd 并断管理回程。双锁内确认两库已停用、声明与版本一致、无补记和停用请求，保留旧目录再换库。重新停用并清除旧观察和稳定证据。恢复巡检与管理，先确认不可用，再解除并核实 Ready 和 PF，最后接通隔离 WAN 验证新旧入口。
4. 冻结后带保护退役，验证新流阻断，撤单验空。集群侧独立核清 Claim、Gateway 和交接后停写、撤账号、移除调用点。首次 RemovalUnconfirmed，等待旧状态自然过期后两次核实 localRemovalVerified。设备不能证明 controllerHandoffVerified。比对备份后仅卸载插件，确认 PF 启用、专用锚消失、SQLite 保留，清理临时资源。

## 最终制品定向补验

**2026-12-30，1.0.0 草稿在一次性隔离环境限定通过，[正式版](release.md)沿用同一插件包。** 使用 [Actions 52635485295](https://github.com/c1emon/opnsense-external-nat/actions/runs/52635485295) 草稿 503164404（`a038648`），配对 [Controller 5fb8a39](https://github.com/c1emon/external-nat-controller/actions/runs/52635476214) 草稿 503184479。附件与 Actions 产物一致。

| 对象 | SHA256 |
| --- | --- |
| 插件 SHA256SUMS | `a6b35f3384bb57c769a2f1e9a8ad8c8fa1487c54e503aa67f437f40bb4dd3bb6` |
| os-external-nat-1.0.0.pkg | `173daf946069875a358e38a9202a0eb529e909ab739b70d9520675273a7e3bb8` |
| Controller SHA256SUMS | `ebaba58459ddb1f3f209920c7047e7d1d1b19c9767799323ac30348a24575dce` |

1. 在 OPNsense 26.7 CE Nano amd64、FreeBSD 15.1-RELEASE-p1 原样安装，pkg 校验通过，控制台报告 Full、零授权和零额度。设备 php85-sqlite3 为 8.5.8，包清单记录 8.5.14。包注解 product_hash 为 undefined、product_tree 为 mismatch。本轮未阻止安装或运行，来源以构建记录和摘要为据。
2. 未注册空库在线备份与独立比对通过。隔离换入停用副本，重置观察证据。夹具注入回退标记，解除停用和退役均返回 PendingOperation。确认回退后仍停用，单独解除后注册，重读确认空锚。未注册时紧急停用曾返回 EvidenceIncomplete，须读回状态并独立核查挂载。
3. 额度 4/4、六项初始授权，使用原批次和超时。真实 HTTPS、PF、双栈新流及 VNET 回显验证 DNAT 与 IPv6 Firewall 双向切换、单协议撤权和 Dynamic UDP 换址。端口偏差由夹具注入事件记录，未实际投递至错误目标。未核清事件时拒绝退役。Controller 在设备完成 Resume 后丢失应答，重连后核清原操作。
4. 两项 Claim 保护下停写、隔离，同版换包保留 revision 82、声明和两条转发规则。准备停用副本 83，活动库停用至 84。停巡检、双锁下核对两库声明、版本、限制及空锚，保留旧目录再换入副本。重新停用并重置证据至 86。核实 Controller 不可用项及保护仍在，显式解除后恢复两项 Ready，再接通测试 WAN 核对实收。
5. 全局冻结，清理期间保留 Claim 并核清写者。永久退役 93 → 95，六条路径阻断。新任期核清至 98，集群侧完成交接。撤账号、去挂载至 99。首次操作未确认，读回注册已关闭，旧锚名称仍在，verify-uninstall 返回 RemovalUnconfirmed。未重复重载或强清连接。名称消失后两次核实 localRemovalVerified，集群侧另证交接。备份比对后仅卸载插件，确认 PF 启用，名称、调用点和定时项消失，SQLite 保留，六条路径仍阻断。

[Controller 侧记录](https://github.com/c1emon/external-nat-controller/blob/main/docs/m5a.md)涵盖两种部署、Claim 交接及证据限制。Incus 使用内存 Store，实际转发由独立 VNET 后端验证。临时环境已清理。仅证明同版本换包、v11 同格式恢复和上述平台范围。未触发原生 XML 损坏，未回滚已退役设备，未重跑完整界面权限矩阵、真实 OVN 或生产容量测试。
