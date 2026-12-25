# P2 静态 IPv4 TCP DNAT 隔离验证

2026-12-25 · [P2.1](p21-validation.md) · [复验方法](../tests/p2/README.md) · [路线图](../ROADMAP.md)

从插件 `a97c70c` 开始，使用 Controller `4e349b9` 的 v1-d2 契约与样例。开始时 Controller HEAD 为 `ac9024a`，共用目录和 gateway-api.md 无差异。所有包均保持 Unsupported。正式客户端仅可复查 capabilities。

外层为本机 Colima 的无网络 Ubuntu 24.04 arm64 容器，未挂宿主目录。内层 QEMU TCG 运行官方 OPNsense 26.7 CE Nano amd64，镜像续传后核对完整 SHA-256 通过。三张网卡均为独立受限用户网络。源码经只读光盘送入来宾。使用 stable/26.7 的 Mk 与 Templates，每个阶段执行 make check、make package、pkg add 和 pkg check -s。首次显式建库、启用挂载、管理员重载后验空。后续包沿用同一台可销毁来宾的 v5 库。

## P2.2 能力与查询 · 0.4.1

- 本地 PHP 8.3 验证 MVC 能力和接口返回、严格过滤、地址去重、断链、双采样变化、授权不可读和本机清单不可读。MVC 使用替身，无 HTTPS 或原生 ACL 结论。
- 来宾 lab22 使用已安装脚本。空规则枚举为空，切换 lan 后先得到 NotReady，授权扩大后列出 192.168.1.1。切回 wan，列出 DHCP 10.0.2.15 和两个附加地址 10.40.0.2、10.40.0.3。双额度为零仍可查询。
- check-association 逐 ID 对照三个决策，预检前后版本与声明不变。显式允许的目标若为另一接口本机地址，check 与 Create 都拒绝，未登记声明。
- 两位独立审查者复核后，补测首次存在、第二次绑定消失时保留 Unknown。重新构包安装后再跑 lab22，额外将运行中的 10.50.0.10 临时加到 LAN，observe 触发 Stopped 和 PF 撤净，移除实验地址后显式删除并验空。
