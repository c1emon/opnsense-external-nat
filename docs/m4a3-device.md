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
