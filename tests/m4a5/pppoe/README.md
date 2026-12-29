# G10–G12 独立 PPPoE WAN

仅在 5g 一次性环境执行。两端均设 `export ENAT_DISPOSABLE_LAB=1`。沿用 [设备夹具](../device.php) 和 [WAN 新流探针](../../../../external-nat-controller/experiments/m4a5/observe.go)。仅测试模拟上游的 IPCP、IPv6CP 和 DHCPv6 IA_NA。无运营商鉴权、PD、正式 LB 或发布资格。

1. OPNsense 26.7 Nano 已通过 [build.sh](../build.sh) 安装实验包。结束以太网测试，删净声明并运行 `php tests/m4a5/device.php clear` 核空。配置须已恢复 wan=vtnet1、10.40.0.2/24、fd40::2/64。在源码根执行 `php tests/m4a5/pppoe/wan.php` 一次。用串口管理。
2. Debian lab-host 的 en6wan 仅保留 lo 和到 vtnet1 的 wan0，移除前轮临时 IP 与路由，无外联、无以太网 DHCP/RA。需 /dev/ppp、iproute2、util-linux、dnsmasq（DHCPv6 和 RA）、无宿主 PPP 配置。将 pppoe 4.0、ppp 2.5.2 及依赖解包至 `/srv/lab/m4a5-wan/tools`。只复制 upstream.sh 到上级 m4a5-wan，保留 pppoe 子目录给脚本创建。日志和租约仅留本次私有目录，不转储。
3. lab-host 执行 `bash upstream.sh first`，重启 Nano。每轮等 `ip -n en6wan addr show dev ppp0` 有预期 IPv4 peer 和 fe80::1 后执行 `bash upstream.sh link`，再按下表时机运行 `bash upstream.sh ipv6`。只在首次 IPCP 后执行 `sh tests/m4a5/pppoe/backend.sh`，核对固定后端的四个监听和双栈回程。任一前置条件失败先排查，禁止把路由缺失计作阻断。

| 轮次 | 操作及期望 |
| --- | --- |
| G10 首拨 | 发放 .2 与 ::2。设备 `php tests/m4a5/device.php configure full` 后 `php tests/m4a5/device.php apply abcd`，记录逻辑版本、实际版本和稳定时间。两族分别在连续满 60 秒且重新核实后开放。执行 `bash upstream.sh down`，观察网关链路、残留地址、旧入口撤销、PF 空和四条声明保留。断线时无 WAN 路径，跳过新流判定。 |
| G11 同址 | `bash upstream.sh same` 后执行 link，延迟 ipv6。记录 IPv4 首次有效采样和恢复，再发放 ::2。前次等待已完成且证据有效时，两族分别独立复核恢复，无需重等。若客户端提前复用旧地址，记录内核属性与 IA_NA 时序，不能据此认定延迟就绪已覆盖。撤净后新端点换版，逻辑版本和 baseRevision 不变。再次 down 并确认撤净。 |
| G11 换址 | `bash upstream.sh change` 后执行 link 和 ipv6。link 将旧 .2/32 和 ::2/128 显式送入新 ppp0。新 .3 与 ::3 稳定前后均对新旧地址发新流，本轮已在重拨前撤净，旧址须持续阻断，新址仅稳定复核后通。设备执行 `php tests/m4a5/device.php delete cd` 核实 IPv6 单独撤销且 IPv4 保持，再 delete ab，复查新旧两族无回显、无后端收件、PF 空，最后 clear 和宿主 down。 |

## G11 快速同址重拨回归

另做一轮，在一次性环境复用上述接入集中器与固定后端。以 .3 为例。先在断线后只读 PF、原生探针和日志，记录规则何时撤净。重新拨通并确认当前地址的 TCP、UDP 均有后端收据。再按以下步骤验证首包。每个协议单独重拨一轮。

1. 预先在来宾 pppoe0 观察指定 WAN 源、新源端口和目标 56301 的包头，限定采集时间和数量。确认新标记未在后端出现，记录当前实例与规则。
2. 只结束本次 en6wan 中的 PPP 会话。先核对接入集中器 PID 文件、网络命名空间及 pppd 子进程的父子关系、可执行路径和命名空间。保留集中器，允许立即重拨。不要等 PF 空，不触发查询或重算。
3. 在上游本地等到旧会话退出、同址 IPCP 路由重新出现，立即从 10.40.0.1 发全新标记。核对实际地址、属性、原生 PF 和后端收据。设备未确认退出且原入口仍匹配时允许实收，后续通知和巡检不得仅因会话变化撤销、重等或刷新端点版本及成功时间。
4. 若设备已确认退出，须核实先撤净、复核后换版重装。只缺 PF 规则且原入口资格仍有效时，按同版修复核对。观察器拒绝跨规则变化判通过时，另查时序和后端唯一标记，并在规则稳定后重测。删除声明、clear、验空，最后停止上游。

## G11 快速换址复测

另起隔离轮次，沿用同一固定后端和地址对。先确认 .2、::2 已开放。切换上游发放 .3、::3，允许立即重拨，不等旧 Anchor 清空。预先开始入口观测，分族记录新链路就绪、旧址路由可用、旧址新流到包、旧规则撤销、端点及收据的先后。旧址 /32 和 /128 均须经新 ppp0 送达。原脚本的分步换址只能验证各检查点，若探测启动晚于撤销，首包窗口仍未覆盖。

按[实际换址判据](../../../docs/m4a-acceptance.md#实际换址的撤销时序)记录事件、巡检与撤销时序。确认旧址新流到达网关。正常检测和执行期间若有收据，逐条核对原授权和固定目标，误投即失败。确认撤净后再发全新标记，旧址须无回显、无收据。新址须满 60 秒并重核后才可开放。整组换回 .2、::2 也重等。若内核短暂保留原址，单列地址属性、IPv6CP 和 IA_NA 时序，不能替代失址后验证。最后撤销、验空和清理。

## G12 事件与巡检取证

- 串口记录 mpd 版本和 `ifconfig -L pppoe0`。用 `/usr/local/libexec/external-nat-ifprobe pppoe0` 核对 boot、索引、iface/ppp/tee/pppoe/tcpmss 节点及 pppIPv6。再用 `php tests/m4a5/device.php facts` 核对[分族绑定与地址](../../../docs/m4a-acceptance.md#pppoe-会话与分族就绪)。区分 Down、Unknown 和可信空集。逐族对照稳定文件的 since、now、absent 和 deadlines。按单调时间核算，不能用拨号时刻推算，不能用断线时长补足等待。采样间隔超过 90 秒须重等。
- 在自主阶段先取原生 PF 和 device.php pf 快照，再查 interfaces/observe。对照 newwanip、过滤器重载、configd 的 Inspect External NAT static mappings 时间及每分钟 cron，分别记录通知与巡检。独立核对主 NAT 和过滤规则的父级调用点及子锚，调用点丢失后需人工恢复仍判失败。期间不调用 inspect、apply 或手动重载。无法区分触发来源时仅报告自主收敛，手动触发单列。
- 每个可路由检查点用 /srv/lab/m4a5-wan/observe 从 10.40.0.1、3ffe:6e61:7404::1 对相应目的地址的 56301 逐族测 TCP、UDP，使用未复用的源端口。核对 ppp0 路由、网关入口到包、专用 Anchor 的 rdr/pass 对及 /tmp/m4a3.receipts。特别核实旧址探测包到达新链路。只有超时不足以证明撤销。
