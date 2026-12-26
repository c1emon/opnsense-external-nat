# M3 设备预验证与联调交接

起点 main 828ac4f。仅操作可销毁的 26.7 CE Nano amd64，SQLite v7，v1-d2，IPv4/TCP/DNAT/Static 单入口。采用 [M2](../tests/m2/README.md) 最终包摘要，拒绝同版本候选。若证实运行缺陷，另升版本，按 [资格规则](api.md#p4-兼容资格)复验。这里不扩展 P5–P8。

## 证据与阶段门槛

| 阶段 | 已有证据和缺口 | 本轮判据 |
| --- | --- | --- |
| 1 审查 | [P3](p3-validation.md) 旧包有正常恢复、回退禁开、失败退避、半对规则和中断。[P4.6](p4-validation.md#p46-隔离复验) 最终包只冷启空库。M2 已有真实流量和单网关竞争 | 分离新连接、PF、SQLite、API 四层证据，历史结论限定原构建 |
| 2 本地 | early 清提示并恢复存储，start 执行 recover 后排队 inspect。StateStore 非阻塞互斥，失败不能推定已清理 | 重跑 journal、interleaving、confirmation、retry、unit41–46。模拟丢响应和迟到写，重建服务核实版本、未决限制和事件。不得按超时重放 |
| 3 隔离设备 | 旧版 boot33、guard35 无法证明当前包带状态启动 | 正常重启分别带有效声明、停止及事件、Pending、Deleting。首次读取直接查库和 PF。核对原声明及版本，未核清不得重开，撤销不得复活，停止和事件独立保留。采样须说明盲区 |
| 4 自主与保护 | M2 未覆盖设备离线维护。lab44/45/46 已验 HTTPS ACL、显式 Restore、过期 Resume、授权损坏、退役 | 无 Controller 下断链、失址、恢复、缺规则，区分定时和触发。错指 B、孤立 pass 必须停整项并撤空，保留 A 声明占用和 B 偏差及撤销证据。撤权后重新授权不能解除停止。删除最后声明后按事件解除，旧请求不得改写。管理员专属停用、退役、孤儿清理沿用 ACL 及本地反例 |
| 5 复审 | 单侧不能证明端点交接 | 独立审查、修正、复审，记录未覆盖项，验空并销毁 |

## 联调接口

V1Controller 的 status 快照失败、MappingAction 的 observe 通道异常均可返回 503 EvidenceIncomplete。只读观察按 M2 有界退避，记录路由、状态、版本及完整性。Controller probe.go 在同版读取后检查两份保护、覆盖、Ready 及 Gateway 风险，任一不满足可报 ProtectionUnknown。分别留证，不从历史瞬态反推唯一原因。

沿用 [M2 网络](../tests/m2/README.md#m21-可重复环境)。双网关仅规划两个无外联网络命名空间，各自拥有独立磁盘、串口、证书、身份、受限管理转发和 WAN 探针。后续显式接入同一隔离后端段，用独立回程路由区分 WAN，避免两个独立同 IP 后端冒充共享 VIP。管理端仅能访问两台指定 HTTPS，禁止 WAN 互通。暂不创建第二台。

[Controller 路线图](../../external-nat-controller/ROADMAP.md#m3让中断和恢复可验证) 已记录 C4/C5 本地验证。联合阶段另验旧主隔离、真实切主与迟到请求、平台撤权、冻结、Secret 消失后按 UID 接续、VIPReservation、同名重建、共享与跨网关责任、模式切换和退役确认。最后一份责任核清前持续保留端点。插件 revision 无法隔离仍持有效权限的旧主。

## 本地与来宾准备记录

- 2026-12-26，断网 Ubuntu 24.04 容器 PHP 8.3、真实临时 SQLite，37 次回归通过。新增 [reconnect](../tests/local/reconnect.php) 在内存设备上组合端口违规与错误目标，模拟撤销加载失败，重建服务核清。Create、Resume 忽略返回后重读，最后声明删除后事件仍在。旧版本写入拒绝。未模拟传输层或旧主隔离。
- [设备脚本及步骤](../tests/m3/README.md)。使用本地 Ubuntu 工具容器，手工安装与 Dockerfile 相同的工具，断网实例由 docker cp 构造只读介质。首次 TCG CPU max 在插件安装前出现 ZFS AVX2 panic，销毁后以 qemu64 从原始镜像启动。管理证书按串口校验 TLS。首次静态 WAN 通过串口执行 wan.php 等价配置，随后用 prepare 安装验包、启用并核实 Full、Ready，revision 1 验空，授权到 2。脚本增量通过更换只读介质带入，未更换插件。
- 有效映射在 revision 5 正常重启，early、start 可见，首次直接比较整条记录和 PF 通过。重建 VNET 前即已恢复原规则对，前后 8443 到 A，8444 及直连 VIP 不通。业务探测限于新连接。
