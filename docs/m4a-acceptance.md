# M4A 单网关验收与共享配置

2026-12-28，P5、P6 在 OPNsense 26.7 CE Nano amd64 隔离来宾限定通过。使用 [v1-d2](../../external-nat-controller/docs/gateway-api.md) 和按场景启用资格的实验包。仅覆盖单网关新连接。[Controller 联合验收](../../external-nat-controller/docs/m4a-acceptance.md)记录目标保护和交接。

## 资格矩阵

每行均核对 TCP 和 UDP。单入口共十种组合，共享仅在列明的协议和模式下有效。

| 来源 | 模式 | 同一目标可授权的共享 |
| --- | --- | --- |
| IPv4 Static | DNAT | 仅 TCP 的 Addresses、Ports、Combined |
| IPv6 Static | DNAT | 无 |
| IPv6 Direct | Firewall | 不参与共享 |
| IPv4 Dynamic | DNAT | 无，每条声明独立判唯一 |
| IPv6 Dynamic | DNAT | TCP、UDP 各自仅 Addresses |

Addresses 允许同端口多址，Ports 允许同址多端口。两项同时启用仍不可混合。Combined 单独涵盖两种纯组合及混合。同号 TCP、UDP 独立占用。公网 IP、协议、端口三者相同的入口始终排他。

## 介质和资格边界

使用可销毁来宾、独立管理网、无外联 WAN 和隔离后端。核对平台、包摘要、原生安装、空库和双 Anchor。同版本号不能区分实验包和候选包。M4A 的 0.10.0 默认候选为 Unsupported、空 profiles。4h、4i 实验包只在隔离构建副本为 IPv4 Static TCP DNAT 启用 Combined，另核对同号独立 UDP。

[1.0.0 候选](c7-compatibility.md)采用上表作为资格上限。Full 表示兼容，首次初始化无授权、共享为空、额度 0/0。须核实设备版本、注册 Anchor、配置本地授权及额度后再核对实际 profiles。升级前隔离写者，核实旧授权、责任与在途操作，按 [P8C](p8c.md) 备份、比对。仅有同版换包和同格式恢复实测。

## 核心复验流程

在[本地](../tests/README.md)用临时 SQLite、接口和 PF 替身覆盖策略与失败路径。来宾先独立核对配置、状态、父级调用、子规则和 WAN 正反新流，再与正式 LB 联测相应场景。结束时核对声明、风险、未决责任与规则均清空，撤权并回收临时资源。

| 阶段 | 操作与判据 |
| --- | --- |
| M4A.1 · 0.7.0 | IPv4 静态 DNAT 在 56301 同时开放 TCP、UDP，分别收发、撤销，另一协议保持 |
| M4A.2 · 0.8.0 / 0.8.1 | 双栈静态地址按族撤销与恢复。共享 Anchor 上另一族绑定未核清时暂停扩张，事实恢复后先应答再重绑 |
| M4A.3 · 0.9.0 | IPv6 DNAT 与 Firewall 双向切换，核对直连、偏差撤回与同批冲突 |
| M4A.4 · 0.10.0 | 固定后端及正式 LB 验证三种共享、批内部分成功、双额度、逐入口撤销与最后清理 |
| M4A.5 · 0.10.0 | [固定后端](../tests/m4a5/README.md)和[隔离 PPPoE](../tests/m4a5/pppoe/README.md)验证失联首次开放、同址重拨、换址、多址与重载。5g 修复后定向通过，5h 正式 LB 十组通过 |
| M4A.6 · 0.10.0 | [6d、6e](../tests/m4a6/README.md)复验混合冲突顺序、额度等待递补、单项撤权、重启与锁忙。正式 LB 分别复验 Combined、Firewall 和 Dynamic |

[IPv4](../tests/m4a1/)、[双栈](../tests/m4a2/)、[直连](../tests/m4a3/)和[多入口](../tests/m4a4/)夹具须与阶段版本配套。在全新来宾核实包与网卡后，按场景逐步执行 device.php，每步完成独立观察再继续。偏差注入只限固定后端隔离盘。联测盘使用独立的 Read、Write 身份，仅允许 Controller 写入，清理后按 [P4](../tests/p4/README.md) 核对验空和权限。

### 3a 边界与升级

Firewall 仅接受 IPv6 Direct、TCP 或 UDP，目标须为 GlobalUnicast，入口与目标 VIP、端口一致。与 DNAT 分开授权，单条规则覆盖接口、协议、目标网段与两端端口。Direct 只生成入站 pass，无需 WAN 持有目标地址。DNAT 使用配对 rdr/pass。切换须先撤销、完整观察、再新建，不得同批复用待释放目标或重置存储。IPv6 确认禁用时仅撤该族，事实未知时保留责任并禁止扩大。

## 4d 共享配置与资格

按[本地管理命令](design.md#p2-本地管理命令)导出整份配置，保留实际 revision 和无关字段。以下为隔离示例，允许两个 WAN 地址和两个端口映射到同一目标 `10.92.0.40:56301/TCP`。编辑后执行 `preflight`，核对受影响的声明再 `commit`，回读状态和实际能力。提交替换整份配置，省略 sharing 或传空数组都会关闭共享。

```json
{
  "revision": "10",
  "interface": "wan",
  "maxMappings": 4,
  "maxEndpoints": 3,
  "stabilitySeconds": 60,
  "inspectionMinutes": 1,
  "sharing": [{
    "family": "IPv4",
    "mode": "DNAT",
    "protocol": "TCP",
    "addressType": "Static",
    "multipleExternalEntries": ["Combined"]
  }],
  "rules": [{
    "name": "lab-tcp",
    "families": ["IPv4"],
    "modes": ["DNAT"],
    "protocols": ["TCP"],
    "addressTypes": ["Static"],
    "addressCategories": ["Private"],
    "externalCIDRs": ["10.40.0.2/32", "10.40.0.3/32"],
    "externalPorts": ["56301-56302"],
    "targetCIDRs": ["10.92.0.40/32"],
    "targetPorts": ["56301"]
  }]
}
```

`rules` 逐条授权，`sharing` 只约束共存。每项须含上述五个字段，模式限 DNAT，按族、协议、Static 或 Dynamic 独立配置。未知字段、重复组合或重复共享方式会拒绝整份配置，空列表维持单入口。设备已验证范围与本地配置取交集。例如 IPv4 Static TCP 仅选 Addresses 时不能混用端口，IPv6 Dynamic 须按 TCP、UDP 分别授权 Addresses。

**收缩前先清理依赖。** 预检与提交都检查等待、停止、删除中及未核清的声明。出现 `Sharing in use by` 时配置不变。按返回的组合与 mappingId 从 Controller 收缩，确认多余声明已删除，再导出、修改与提交。仅停转或撤权仍保留声明。自动回退保护期间禁止扩张。

### 4d 共享配置与事务

`sharing` 独立入表，与配置和映射按事务保存，提交前失败回滚。共享配置损坏或资格不明时暂停依赖它的开放与修复，保留可核实的清理。先核对同目标的存量、在途、待清理及本批申请，再分配逻辑和实际额度。等待项占逻辑额度，未核清入口继续占实际额度。逐项回读，删除核实后独立重算。

## 5b 逐址存储

M4A.5、6 实测使用新建 SQLite v10。逻辑声明与实际尝试分开，每个尝试以 mappingId、mappingVersion、规范 IP 和 endpointVersion 关联，撤净后重现须换版。P7.2 起使用 SQLite v11，新增稳定期和巡检间隔。拒绝其他格式，保留原库，不自动迁移或重建。

### 发现与稳定

在一个逻辑 WAN 上按完整授权逐条筛选，再合并去重。IPv4 先判唯一，歧义时撤净，恢复唯一后重新计时。IPv6 只用实有合规公网单播，核实首选及有效寿命，逐址增减。未知与确认空集分开处理。启动、网络事件、巡检可在零映射时计时，默认每分钟巡检，连续稳定满 60 秒后重新取证。只读查询不能启动或延长计时。重启或连续性不可证时重等。

### PPPoE 会话与分族就绪

单链路 pppoeN 分别核对 IPCP、IPv6CP 和接口实际地址。会话变化本身不重置已稳定地址。持续匹配的原入口保留版本，已撤净的同址重现须复核并换版。已满期且恢复依据仍可信时可在同址复核后开放，掉线时间不能补足未完成的等待。整组换址再切回须重新计时。

### 5d 自主执行

Controller 先保护目标，提交 Dynamic DNAT 时省略 externalAddress。零入口仍占逻辑额度。插件在原授权内自主开放、收缩和重试，跟随不改变逻辑版本。先核清未决和退出，再按资格、冲突、额度逐址执行。开放前登记 Pending，加载后分别读回父级调用和子规则，删除须核清全部可恢复影响。

### 实际换址的撤销时序

确认失址即撤旧并核实，不等新址稳定。检测与撤销期间旧址新流只允许到原授权且仍受保护的目标，禁止提前释放 VIP。第二轮快速换址有两条旧 IPv4 新流到原固定后端，符合此边界。同址重拨时丢失两个父级调用点且需人工恢复，阻断当轮验收。

### R2 注册与运行核验

系统重载钩子只注册已授权空锚或已核清的有效存量，核对归属、版本、配对与保护状态。外来、嵌套、半对及未决规则均阻止两处挂载。子规则存在不能证明已生效。钩子不等待插件锁，不同步重放。

### R3 重载协调与恢复

涉及 PF 时先取系统规则文件共享锁，再取插件排他锁。重载期间保留巡检提示，紧急停用可先在插件锁内持久化，撤销须重新取双锁。Dynamic 开放确认发现双调用缺失时，仅在主规则稳定、无外部引用、子规则完全匹配且授权和保护有效时转入待撤销。先撤净，待合法重载恢复挂载后复核。单侧缺失或归属不明仍走保护路径，不主动全局重载。

### 原生锁与恢复

5g-R5 验证 pfctl 继承描述符 3（插件）和 4（系统），同址重拨分族恢复，重载延迟后巡检接续，锁忙停用后撤净。未触发需人工修复的双调用缺失，未注入系统加载失败回退。5h 多址使用手加别名和主动巡检，未验证运营商分配多个地址。

## 版本与补测

6d、6e 对应产品 `34bb672` 和夹具 `31aa108`。随后 `d7609f9` 修正仅更新展示信息也会启动稳定计时的问题。apply 仅对含 Dynamic Create 或 Restore 的批次采样。[时序回归](../tests/local/dynamic-execution.php)在禁网容器通过，该修复未随本轮实验包上机。后续候选实测及待复验项见 [M5A](m5a.md)。
