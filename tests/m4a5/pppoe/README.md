# G10–G12 独立 PPPoE WAN

仅在 5g 一次性环境执行。两端均设 `export ENAT_DISPOSABLE_LAB=1`。沿用 [设备夹具](../device.php) 和 [WAN 新流探针](../../../../external-nat-controller/experiments/m4a5/observe.go)。仅测试模拟上游的 IPCP、IPv6CP 和 DHCPv6 IA_NA。无运营商鉴权、PD、正式 LB 或发布资格。

1. OPNsense 26.7 Nano 已通过 [build.sh](../build.sh) 安装实验包。结束以太网测试，删净声明并运行 `php tests/m4a5/device.php clear` 核空。配置须已恢复 wan=vtnet1、10.40.0.2/24、fd40::2/64。在源码根执行 `php tests/m4a5/pppoe/wan.php` 一次。用串口管理。
2. Debian lab-host 的 en6wan 仅保留 lo 和到 vtnet1 的 wan0，移除前轮临时 IP 与路由，无外联、无以太网 DHCP/RA。需 /dev/ppp、iproute2、util-linux、dnsmasq（DHCPv6 和 RA）、无宿主 PPP 配置。将 pppoe 4.0、ppp 2.5.2 及依赖解包至 `/srv/lab/m4a5-wan/tools`。只复制 upstream.sh 到上级 m4a5-wan，保留 pppoe 子目录给脚本创建。日志和租约仅留本次私有目录，不转储。
3. lab-host 执行 `bash upstream.sh first`，重启 Nano。每轮等 `ip -n en6wan addr show dev ppp0` 有预期 IPv4 peer 和 fe80::1 后执行 `bash upstream.sh link`，再按下表时机运行 `bash upstream.sh ipv6`。只在首次 IPCP 后执行 `sh tests/m4a5/pppoe/backend.sh`，核对固定后端的四个监听和双栈回程。任一前置条件失败先排查，禁止把路由缺失计作阻断。

| 轮次 | 操作及期望 |
| --- | --- |
| G10 首拨 | 发放 .2 与 ::2。设备 `php tests/m4a5/device.php configure full` 后 `php tests/m4a5/device.php apply abcd`，记录逻辑版本、实际版本和稳定时间。两族分别在连续满 60 秒且重新核实后开放。执行 `bash upstream.sh down`，观察网关链路、残留地址、旧入口撤销、PF 空和四条声明保留。断线时无 WAN 路径，跳过新流判定。 |
| G11 同址 | `bash upstream.sh same` 后执行 link，延迟 ipv6，先查新 IPCP 实例及 IPv4 独立重等与恢复。再发放 ::2，记录实际 IA_NA 可用时刻和 IPv6 独立重等。若客户端提前复用旧租约，按实际时序记录，不能据此认定延迟就绪已覆盖。恢复后实际版本更新，逻辑版本和 baseRevision 不变，网关 revision 随实际写入推进。再次 down 并确认撤净。 |
| G11 换址 | `bash upstream.sh change` 后执行 link 和 ipv6。link 将旧 .2/32 和 ::2/128 显式送入新 ppp0。新 .3 与 ::3 稳定前后均对新旧地址发新流，旧址一直不通，新址仅稳定复核后通。设备执行 `php tests/m4a5/device.php delete cd` 核实 IPv6 单独撤销且 IPv4 保持，再 delete ab，复查新旧两族无回显、无后端收件、PF 空，最后 clear 和宿主 down。 |

## G11 快速同址重拨回归

另做一轮，在一次性环境复用上述接入集中器与固定后端。以 .3 为例。先在断线后只读 PF、原生探针和日志，记录规则何时撤净。重新拨通并确认当前地址的 TCP、UDP 均有后端收据。再按以下步骤验证首包。每个协议单独重拨一轮。

1. 预先在来宾 pppoe0 观察指定 WAN 源、新源端口和目标 56301 的包头，限定采集时间和数量。确认新标记未在后端出现，记录当前实例与规则。
2. 只结束本次 en6wan 中的 PPP 会话。先核对接入集中器 PID 文件、网络命名空间及 pppd 子进程的父子关系、可执行路径和命名空间。保留集中器，允许立即重拨。不要等 PF 空，不触发查询或重算。
3. 在上游本地等到旧会话退出、同址 IPCP 路由重新出现，立即从 10.40.0.1 发全新标记。单独核对新实例、网关到包和后端收据。稳定期内预期阻断。TCP 如需确认是否实收，可用回显模式发送标记，此时成功回显即业务失败。
4. 观察器会拒绝跨规则变化判定通过。此时核对后端唯一标记，任何提前实收都算失败。没到包或发送晚于撤销时不能判定不存在窗口。核清后续撤销、稳定期及重开，删除声明、clear、验空，最后停止上游。

## G12 事件与巡检取证

- 串口记录 mpd 版本、`ifconfig -L pppoe0`、`/usr/local/libexec/external-nat-ifprobe pppoe0` 和 `php tests/m4a5/device.php facts`。按 [会话判据](../../../docs/m4a5.md#pppoe-会话与分族就绪) 核实 boot、索引、iface/ppp/tee/pppoe/tcpmss 节点及 pppIPv6。Down、Unknown、地址列表为空须区分。逐族用稳定文件的 since、now 单调毫秒对照，不用拨号命令时间推算。间隔超过 90 秒须重等。
- 在自主阶段先取原生 PF 和 device.php pf 快照，再查 interfaces/observe。对照 newwanip、过滤器重载、configd 的 Inspect External NAT static mappings 时间及每分钟 cron，分别记录通知与巡检。期间不调用 inspect、apply 或手动重载。无法区分触发来源时仅报告自主收敛，手动触发单列。
- 每个可路由检查点用 /srv/lab/m4a5-wan/observe 从 10.40.0.1、3ffe:6e61:7404::1 对相应目的地址的 56301 逐族测 TCP、UDP，使用未复用的源端口。核对 ppp0 路由、网关入口到包、专用 Anchor 的 rdr/pass 对及 /tmp/m4a3.receipts。特别核实旧址探测包到达新链路。只有超时不足以证明撤销。
