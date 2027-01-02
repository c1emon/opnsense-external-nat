# 测试入口

## 本地回归

在仓库根目录运行。使用一次性无网络 root 容器，PHP 8.3 CLI 含 SQLite3 和 SimpleXML。宿主仅只读提供插件、测试和同级 Controller 的 [Gateway API v1 样例](../docs/api.md)。临时库和锁在容器内。

```sh
docker run --rm --pull=never --network none --read-only --tmpfs /tmp:rw,nosuid,nodev \
  --cap-drop ALL --security-opt no-new-privileges \
  -v "$PWD/net:/work/net:ro" -v "$PWD/tests:/work/tests:ro" \
  -v "$(cd ../external-nat-controller/contracts/gateway/v1/examples && pwd -P):/examples:ro" \
  -e ENAT_EXAMPLES=/examples -w /work php:8.3-cli-alpine sh tests/run-local.sh
```

[运行脚本](run-local.sh)检查 PHP 语法，逐进程执行 P2–P4 用例、短写变体和 [local](local/) 下的回归。[support](support/) 提供共用断言和设备替身。测试使用真实临时 SQLite，原生 PF、开机、ACL、HTTPS 和系统重载须在另行授权的隔离来宾验证。

| 专项 | 运行方式 |
| --- | --- |
| 跨仓 | 从 [Controller](../../external-nat-controller/docs/m4a-acceptance.md) 运行跨仓用例。[标准输入输出桥接](support/dual-wire.php)仅接受预设测试事件，模拟接口、时间与 PF |
| 管理页面 | 在 `tests/web` 运行 `pnpm install --frozen-lockfile --ignore-scripts` 和 `pnpm test`。用 `CHROME_BIN` 指定已有 Chromium 或 Chrome。请求使用本地响应，不覆盖原生 Volt 和会话 |
| 性能 | [离线采样](p8a1/README.md)单独运行，普通回归不设墙钟耗时门槛 |
| 生命周期 | 另执行 `sh tests/p8c/run.sh`，通过禁网容器检查安装路径。禁止在设备上直接运行内部脚本 console.sh |

## 查询竞争与错误诊断

[query-wait.php](local/query-wait.php) 用真实 flock 和模拟单调时钟验证取锁范围、双锁总预算、等待时释放过滤器锁、版本变化及停用保护。另查紧急停用、管理 retry 和直接调用重算不等待、回调不重放。[query-errors.php](local/query-errors.php) 使用临时 SQLite 区分 BUSY、不可用和无效状态，并检查状态查询与巡检拒绝异常回退标记且保留原始证据。

[inspection-contention.php](local/inspection-contention.php) 使用真实文件锁、临时 SQLite、模拟时钟和 PF 替身，核对巡检各阶段共用预算、短时争锁恢复采样、超时保留待办、90 秒连续性边界，以及等待期间注册、停用和删除声明的行为。[P8C](p8c/queries.php) 另用独立进程持锁，检查实际巡检脚本的两轮尝试、失败日志、退出码、空输出和待办。

[rollback-withdrawal.php](local/rollback-withdrawal.php) 覆盖异常回退标记下的撤销。普通删除未完成时，巡检和手工重试只能撤销已登记任务，保留无关合法规则。停用已持久化且首次撤销失败时，巡检仍须尝试清除残留规则。端口违规与新停用请求并存时，还须保留停用请求和违规证据。上述场景都不能误消费异常标记。

执行 `sh tests/p8c/run.sh` 时，[queries.php](p8c/queries.php) 在容器内持锁并启动实际 CLI 子进程，核对 stdout、stderr、退出码、元数据缺失和数据库不变。通过[故障注入](p8c/query-fault.php)触发异常和未屏蔽的 PHP 警告，检查控制台与 syslog 替身收到的内容已脱敏。页面测试通过本地响应检查诊断及历史数据提示。上述检查不覆盖 FreeBSD、原生 configd 或真实 PF。

## 多 Anchor 共存定向复验

日常回归自动执行 [anchor-coexistence.php](local/anchor-coexistence.php) 和 [anchor-conflicts.php](local/anchor-conflicts.php)。前者使用合成主表检查挂载、双读与缺席，后者覆盖直接转换、受管混合映射的分配、修复、冲突停撤及删除。[管理验证](local/management-install.php)与[页面测试](web/setup.test.cjs)另查计数和重载保护。

2026-12-31 在 Incus dev 的 lab-host 内用 KVM 创建临时 OPNsense 26.7 Nano amd64 来宾，FreeBSD 15.1-RELEASE-p1、PHP 8.5.8。镜像按 [M3 已记录摘要](m3/lab#L25)核验。QEMU 网络命名空间只有回环，两张虚拟网卡各接隔离的受限用户网络。通过只读介质载入提交 `1e692a6` 的插件库，串口运行一次性夹具。仅在该来宾加载合成主表，调用 RuntimeReader、PfObservation、StaticAnchor 和 DnatConflict 核实真实 PF。

- 分别用无邻居、前置、后置及通配邻居验证挂载、验空、静态 IPv4 UDP DNAT 与 IPv6 TCP Firewall（Direct）混合加载、双读 Match、范围内 Clear、独立调用计数和撤销。
- 后置独立 Anchor 内保留外部地址、协议和端口均与受管入口相同的 UDP 转换及独立过滤规则。插件加载和撤销前后该 Anchor 的转换及过滤清单一致。
- 主表直接 DNAT 冲突、IPv6 直连原入口被占及其他入口转换至直连目标均返回 AdminConflict。重复 RDR 调用和后续普通过滤规则均未通过挂载核验。
- 最终 31 项断言通过，PF 启用，自有 RDR 和过滤清单均为空。来宾关机，临时磁盘及介质已清理。

以上合成主表实验未安装发行包、运行 miniupnpd 或通过 OPNsense 原生回调生成主表。未测业务流量、真实 HTTPS、Controller、Claim 或生产环境。历史 [M5A 结论](../docs/m5a.md)仅适用于其原有制品。

### 原生注册、miniupnpd 和 IPv4 新流

2026-12-31 在 Incus dev 的 lab-host 内另建一次性 OPNsense 26.7 Nano amd64 来宾（FreeBSD 15.1-RELEASE-p1、PHP 8.5.8）。QEMU、模拟 WAN 客户端和 LAN 后端分别使用隔离的网络命名空间，均无默认路由。仅在隔离链路内模拟非私有 WAN 地址。管理走串口。

- 用来宾的 pkg 签名仓库校验离线依赖，安装 os-upnp 1.10_1 和 miniupnpd 2.3.13,1。启用 IGD 和 PCP/NAT-PMP，secure_mode=yes，pcp_allow_thirdparty=no。只准测试客户端映射指定端口。
- 从 `66013eb` 干净源码和 OPNsense plugins `79dbe8c` 的 Mk、Templates 在来宾内执行 make check、make package 和 pkg add。保留分支版本及 VerifiedBuild。实验包 SHA256 为 `7f4b4382c32f1d3e47703cd8f79f9122eefd89bb8b9b343905c210cfd7df1ae8`，包号沿用 1.0.0，与已发布包内容不同。pkg check -s 通过，已安装 PHP 库与分支源码逐文件一致。
- 先从 LAN 申请真实租约，再登记 External NAT。原生 `configctl filter reload` 后，rules.debug 第 41–42 行为 RDR 调用，第 133–134 行为过滤调用。两组均为 external-nat 在前、miniupnpd 在后，PF 实际读回一致。miniupnpd 另有头部 NAT 调用。首挂验空通过。
- 来宾内通过 MappingService 分别申请 IPv4 Static 和 Dynamic，均为 Allow、Accepted、Match。每轮在三条映射同时存在时原生重载一次。两轮重载前后对比 External NAT 两类规则及 miniupnpd 转换清单，内容一致。Static 的 mappingVersion / endpointVersion 保持 3 / 3，Dynamic 保持 9 / 10。三次重载前后 miniupnpd PID 相同。

每个检查点均独立发起 WAN 新连接或新 UDP 请求。重载前后结果相同的合并展示。三个 LAN 目标端口依次为 8080、8081、8082，返回不同标记。超时表示本轮未收到响应。

| 检查点 | External NAT TCP 45678 | UPnP IGD TCP 45679 | NAT-PMP UDP 45680 |
| --- | --- | --- | --- |
| 申请前 | 超时 | 超时 | 超时 |
| 两个租约已建立，首次挂载重载前、后 | 超时 | IGD | PMP |
| Static 安装后、重载后 | ENAT | IGD | PMP |
| 删除 Static | 超时 | IGD | PMP |
| Dynamic 安装后 | ENAT | IGD | PMP |
| 单独删除 IGD | ENAT | 超时 | PMP |
| 恢复 IGD、删除 NAT-PMP | ENAT | IGD | 超时 |
| 恢复 NAT-PMP，Dynamic 重载前、后 | ENAT | IGD | PMP |
| 删除 Dynamic | 超时 | IGD | PMP |
| 释放剩余租约 | 超时 | 超时 | 超时 |

最后清空实验授权。revision 16，Ready、Verified，独立 RDR 和过滤调用各 1 个，映射与端点用量均为 0。PF 启用，双方转换和过滤清单均为空。来宾关机，临时网络、磁盘、介质及回显进程已清理。

该轮使用独立外部端口和固定 WAN 地址，Dynamic 稳定期设为 1 秒。未验证同端口抢占、重载瞬间零中断、WAN 换址、IPv6 流量、PCP 协议、Controller 联调、HTTPS 或 Claim。未在生产环境执行。结果仅适用于上述实验包与环境。

## PPPoE 离线复验

[C 夹具](local/pppoe-probe.c)仅使用合成的 netgraph 回包。使用匹配的头文件编译，不访问内核接口。

```sh
cc -Wall -Wextra -Werror -O2 tests/local/pppoe-probe.c net/external-nat/contrib/pppoe.c -o /tmp/enat-pppoe-test
/tmp/enat-pppoe-test
```

## 隔离来宾

仅使用对应版本的源码、脚本和样例，在可销毁、无外联环境运行。核实包摘要、设备身份、初始空态和网络隔离，再执行场景。检查声明、未决、规则和流量后清理临时资源。旧实验脚本可能注入故障或更改配置，禁止用于现有网关。

- 安装、接口和最小写入见 [M1.2](m12/README.md)、[M1.3](m13/README.md)、[M1.4](m14/README.md)。
- 静态策略、巡检与恢复见 [P2](p2/README.md)、[P3](p3/README.md)、[P4](p4/README.md)。[M2](m2/README.md) 使用 0.6.7 最终包，[M3](m3/README.md) 复验失联和重启。
- [M4A](../docs/m4a-acceptance.md) 覆盖双栈、多入口和动态跟随。按场景选用[固定后端](m4a5/README.md)、[PPPoE](m4a5/pppoe/README.md)或[综合联测](m4a6/README.md)。
- 设备性能、容量和生命周期见 [P8A](p8a1/device.md)、[P8B](p8b/README.md)、[P8C](../docs/p8c.md)。
