# M4A.5g 固定后端设备验证

2026-12-28 · [联合记录](../../external-nat-controller/docs/m4a5-lab.md) · [设备步骤](../tests/m4a5/README.md) · [PPPoE 步骤](../tests/m4a5/pppoe/README.md)

**首轮按原判据未通过。快速同址重拨时 IPv4 TCP、UDP 各有一条新流提前实收。** 详情见[断链窗口和新流证据](../../external-nat-controller/docs/m4a5-lab.md#g11-失败与-g12-撤销时序)。实验包不能取得 Dynamic 资格。

以下为首轮原始记录。后续[地址恢复规则](m4a5.md#发现与稳定)允许同址重拨时保留仍合规的原入口。新的[复测步骤](../tests/m4a5/pppoe/README.md)要求区分同址恢复与快速换址，尚未在设备执行。

## G01 构建与资格

全新 OPNsense 26.7 CE Nano amd64 KVM 来宾。镜像与官方构建材料沿用 [4h 来源及摘要](m4a4-device.md#介质和资格边界)。插件基线 `207e131`，Controller 仓库基线 `5f5ffcf`。两个包分别执行原生 make check、make package、安装、pkg check -s 和 Anchor 验空。

| os-external-nat 0.10.0 | SHA-256 |
| --- | --- |
| 仓库候选，Unsupported | `d0647cc3b4678d24cdaf9ee9775243f078e9d1b669c99dd6bf6bba12ba914641` |
| 仅限本轮的实验包 | `0cb9f9751be592d4acc095dc01e4daba5ee9a9f47ccbb52f444d3fb9b0ff2a8b` |

仅在独立副本使用[实验组合](../tests/m4a5/VerifiedBuild.php)。Dynamic DNAT 涵盖 IPv4 TCP Ports、IPv4 UDP 独立、IPv6 TCP 和 UDP 各自 Addresses。另有 IPv4 Static TCP 用于混合分配。未放开默认候选，未验证其他组合、正式 LB 或生产资格。安装后执行 configctl cron restart，核对 root 每分钟调用 external-nat inspect。

## G02–G03 地址来源和筛选

在隔离 WAN 用 dnsmasq 发放 DHCPv4 和 DHCPv6 IA_NA。启动和重配均观察到 10.40.0.2 的 ACK 和 3ffe:6e61:7404::2 的 REPLY。核对双栈绑定模式、设备、索引、IPv6 首选和有效期。改用纯 RA 并临时开启 use_tempaddr，内核同时出现正常与临时 SLAAC 地址，采集仅保留正常地址。临时地址开关随后还原。另核对 DAD 未完成、首选期为零和短寿命到期，均未作为可用地址。授权只含 ::2、::3，未对 SLAAC 生成地址做业务开放。后续以太网换址使用接口实有地址的受控增删。

## G10–G11 单链路 PPPoE

清空前轮声明、策略和专用 Anchor，移除上游以太网地址、邻居和静态路由，再换成隔离 PPPoE 上游。pppoe-server 4.0、pppd 2.5.2 和 dnsmasq 2.91，设备 mpd5-5.9_19。接口 pppoe0，索引 8，MTU 1492。三个连接在同一启动期。逐次对照原生 ifprobe 和 ngctl，五列为十进制节点 ID。

| 会话 | iface | ppp | tee | pppoe | tcpmss | IPv4 与 IA_NA |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| 首拨 | 7 | 8 | 9 | 14 | 21 | .2、::2 |
| 同址重拨 | 7 | 8 | 9 | 158 | 179 | .2、延迟发放 ::2 |
| 换址重拨 | 7 | 8 | 9 | 158 | 362 | .3、::3 |

三轮 IPv6CP 均接入，pppIPv6 为 true，全局 IA_NA 为 /128。换址时只靠前四个编号无法区分会话。两次断链均观察到 Down，内核仍有 tentative 的旧 ::2，设备双栈候选均为空。重拨初期曾短暂采到上轮 ::2，随后地址消失，分钟巡检清除了旧样本。延迟发放同址后稳定起点为 255072 ms，早前的 151912 ms 未沿用。IPCP 重建、地址时序及 PF 均按实际采样判断。

仅验证该单链路、tcpmssfix、IPCP 和 IPv6CP 组合。未覆盖纯 IPv6 拨号、PD、运营商鉴权、非标准拓扑、物理断电或所有网卡的同名重建。

## 快速同址重拨的阻断项

上述三轮在重拨前均核实旧规则已空。补测让同一接入集中器在断线后立即接受重拨。pppoe0 索引仍为 8，实例从 7.8.9.158.635 变为 7.8.9.158.735，再变为 7.8.9.158.838。每次重拨后都能观察到新实例重新计时和规则撤净，但重拨刚恢复时两个新源端口已分别送达后端。结果只证明本轮 IPv4 探测提前进入，不推导其他族或线路的失败率。

[事件回调](../net/external-nat/src/etc/inc/plugins.inc.d/external_nat.inc)异步请求检查。[规则渲染](../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/StaticAnchorRules.php)的匹配条件包含设备名、协议、地址和端口。规则标签可区分端点版本，无法识别报文进入的拨号代次。新会话复用同名同址时，在用户态完成撤销前仍可能命中旧规则。缩短巡检周期无法保证先后顺序。

首轮按会话变化判定失效，当时提出验证恢复转发前撤净并防止并发重装，或在数据面隔离不同会话。现行[复测](../tests/m4a5/pppoe/README.md)按地址判断，单纯换会话不要求撤旧。仍须允许立即重拨，独立验证真实换址后的旧址新流。未经验证保持资格关闭。
