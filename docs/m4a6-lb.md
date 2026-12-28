# M4A.6e 正式 LB 联测设备记录

[联合记录](../../external-nat-controller/docs/m4a6-lab.md) · [夹具使用说明](../tests/m4a6/README.md) · [6d 固定后端](m4a6-device.md)

产品代码 `34bb672`，实验夹具 `31aa108`。在同一份已校验的 OPNsense 26.7 CE Nano amd64 镜像上分别新建三个可写盘，构建时三块网卡均无外联。逐盘构建、安装、校验默认候选和实验包，每次均确认双 Anchor 空且无风险。下表为 0.10.0 各包的 SHA-256。

| 场景 | 默认候选 | 隔离实验包 |
| --- | --- | --- |
| combined | `1af90f9c663d8e5da0f555305546bd559f95abfacbde11a012629eaf4da2c1fc` | `ab5bb3e86f0285a669283d771e364db4754783be184c6e808c6dd40d96d42662` |
| firewall | `5d571f5f83e98d29d49a053b7bc03e76cef1332f476ae6d35f6eb5fa056e2ad2` | `6d52aec0a721657ef3574f75f384010ee4942c282570c79c3d557c795407e532` |
| dynamic | `aaae0fbf3a5bc0f2f01f62d77642310006d7c13ced7cdeccc37207a9c494b4e9` | `3ddbb5e8875fa8b4f8d2f708227f5e98edff3bea06b235cf288469dad328c7f5` |

每轮单独使用受限管理网、无外联 WAN、业务回程。每轮加载实验包后均在版本 2 验证实际组合和额度。combined 公布 1 项，3/2，仅 IPv4 TCP Static Combined。firewall 公布 6 项，4/4，不启用共享。dynamic 公布 4 项，4/6，仅 IPv6 TCP、UDP Dynamic Addresses。默认候选资格未变。

首轮与第二轮分别在版本 30 和 41 撤净。撤权后版本 31 和 42 均为零组合、无规则、无 Anchor 风险。

动态轮以本地 PPPoE 上游分配范围外的 .4，随后分配 .2、::2，再换到 .3、::3。换址时核对新旧地址到同一 ppp0 的路由。同址重拨时两条 IPv4 端点保留，IPv6 先撤后恢复。另用 IPv6 别名和主动巡检验证逐址增减。最后版本 70 撤净，撤权后版本 71 验空。三轮均清理临时账户并核对父级调用点。

同版包按摘要区分。范围限上述实验组合、单网关和新连接，未启用默认资格。
