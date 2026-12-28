# M4A.3 设备复验

[本地设计](m4a3.md) · [联测拓扑及独立观察](../../external-nat-controller/docs/m4a3-lab.md)

## 介质与约束

OPNsense 26.7 CE Nano amd64，原始压缩镜像 SHA-256 为 `28d5e2f37e40d87468a924e3006ef10e2ddc6de485b85333d9e3958c84d0cb9d`。Mk 和 Templates 来自官方 plugins 的 `79dbe8caaa0445850861a360923566638a10ec7f`。管理、WAN、回程网卡和隔离边界沿用 [M4A.2f](m4a2-device.md)。来宾无外联，按阶段使用全新磁盘。源码和 Controller 样例通过只读介质传入。

在一次性来宾核对主机、网卡、介质摘要和空库后执行。仅候选盘运行 backend.sh。该脚本在 VNET 内创建两族 TCP、UDP 监听，按完整标记追加实收记录。lab-host 只通过串口读取必要的规则、空态和收据。

```sh
export ENAT_DISPOSABLE_LAB=1 ENAT_EXAMPLES="$PWD/contracts/gateway/v1/examples"
sh tests/m4a3/build.sh
sh tests/m4a3/backend.sh
php tests/m4a3/device.php fixed
```

每步单独运行 [device.php](../tests/m4a3/device.php)，等独立观察完成后再进入下一步。运行 drift 时只在固定后端的隔离来宾临时改变专用 Anchor 内一条规则，核对偏差、停止及撤回证据。禁止在其他设备运行。清退后按 [P4.5 与 P4.6](../tests/p4/README.md)复核权限、接口和退役。管理身份和证书仅供本轮使用。

## 3g · 0.9.0 候选

2026-12-28。插件 `19a1530`，Controller 样例 `405faae`，候选包 SHA-256 为 `03901e78e0d676412f1c7965976972ee6979b3bc6d50eef5ab2f79f2fc136ee1`。通过 make check、make package、安装、包校验、建库、挂载和空态核对。长 IPv6 地址在默认 sockstat 输出中截断，改用宽列及端口筛选单独核实四个监听。候选保持 Unsupported 和空 profiles。

- 本地授权只允许指定两个 VIP，直连两协议获准，相邻 IPv6 被拒。首次开放的逻辑版本与端点版本为 3、6、9、12，顺序为 TCP4、UDP4、TCP6、UDP6。原生 PF 中直连规则只有入站 pass，TCP 含 S/SA，UDP 无 flags，行尾为独立的 enat_fw_ 标签。
- 仅重建 IPv6 UDP 后版本为 18。将 TCP6 直连端口改为 56302，设备报告 PortViolation，停止该声明并核实偏差撤回。独立观察只剩两项 IPv4 和 UDP6。解除事件后显式 Restore，TCP6 端点换为 24，UDP6 仍为 18。
- 双向切换时，批内撤旧成功，两项新建均因 EntryConflict 拒绝。确认只余 IPv4，才分别重新提交 IPv6 DNAT 和 Firewall。新端点先为 30、33，后为 39、42。IPv4 维持 3、6。按族撤净到 revision 50，清授权到 51。完整动作、检查点及 96 条新流见[固定后端记录](../../external-nat-controller/docs/m4a3-lab.md#3g--固定后端)。
- `lab45 --candidate=0.9.0` 核实原生 HTTPS、七路由、权限、配额、令牌、目标偏差和恢复。lab44 通过独立重绑和交叠事件阻挡。两轮各七个临时用户均已回收。移除测试授权后版本为 105，lab46 退役复核版本为 117，live 和规则数均为零，emptyVerified 为真，anchorRisk 为假。包校验通过，正常关机。

## 3h · 0.9.0 最终实验包

插件 `26127e3`，Controller 样例 `5c0c07e`。SHA-256 为 `44e6b35a07e769a25e22385920eb5ce8b3065e53caf35e3e3d93feb4e77faea6`。候选包与最终包同版本，必须按摘要区分。先在全新盘检查源介质。首次串口检查没有返回结束标志，确认尚未解包，分段重试并复核摘要后才开始构建。通过检查、打包、安装、挂载、空态和 pkg check。导出的包与来宾、lab-host 摘要一致，抽查 Snapshot.php 与 mapping.php 符合构建源码。

`lab45 --full=0.9.0` 与 lab44 在独立来宾通过，两轮临时用户均已回收。使用 `php tests/m4a3/device.php lb` 设置精确的两族目标及端口，测试管理身份只有 Read 和 Write。此时由 Controller 独占映射写入。活动期间独立观察 PF 和业务端收据。device.php 的 inspect 只认识固定后端的标识，不用于判断 LB 活跃映射。

授权前清至 revision 54，启用后为 55。原生 HTTPS 复核 Full、六项单入口组合与 4/4 额度。Status 首次 Unknown，完整 Observe 后 Ready。通过[真实 LB 和 WAN 验证](../../external-nat-controller/docs/m4a3-lab.md#3h--正式-lb-联测)，由四项 DNAT 切到 IPv4 DNAT 与 IPv6 Direct 并存，再切回。管理失联和重启期间原规则不变。切换时两族共用专用 Anchor，保留的 IPv4 两项从头到尾没有换标签。

联测结束时严格 TLS 复查 Ready、revision 109、用量 0/0，保护完整、无事件、专用 Anchor 零行。撤销联合用户并清授权到 110。lab46 对授权损坏、退役回读失败进行复验。终态 122，retiring 为真，映射、端点、事件、临时用户及专用规则全为零，测试 ACL 已移除，emptyVerified 为真、anchorRisk 为假。pkg check 通过。两轮均正常关机，临时盘、证书、账户凭据及介质已清理。只保留忽略目录下的最终实验包，权限 0600。本轮没有物理设备或生产验收。
