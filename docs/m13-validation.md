# M1.3 运行读回与 IPv6 实验

2026-12-25 · [M1.2 基线](m12-validation.md) `d391ff1` · [复验步骤](../tests/m13/README.md)

## 0.2.3 命名统一及全新安装复验

2026-12-25。全新 OPNsense 26.7 CE Nano amd64，QEMU TCG。外层 Linux 容器只有回环，无 IPv4 或 IPv6 默认路由。三张模拟网卡均为 restrict=on，WAN 为 vtnet0，管理为 vtnet1。HTTPS 只转发到容器回环并与串口证书指纹核对。使用一次性账号，未访问 Incus 或真实网关。

来宾执行 make check、make package、pkg add、pkg check -s。实验包 `os-external-nat-0.2.3.pkg` SHA-256 为 `95300f1b6e524f0c34b3afd98172f2ef73f89e4d27db93b6fe1cdbacb5500cd1`，串口导出后摘要匹配。包内 19 个 src 文件与工作树一致，未包含旧名文件。

| 范围 | 本轮结果 |
| --- | --- |
| 数据与命令 | 全新来宾在初始化前拒绝读取，连续 5 次失败无临时文件增长。新脚本初始化版本 0，启用后 1，重启仍为 1，授权后 2，撤权后 3。`configctl external-nat snapshot` 成功，旧命令被拒绝。仅保留旧名实验目录时返回 EvidenceIncomplete，不读取旧库或创建新库，恢复新目录后仍为 3 |
| 文件与权限 | 新 SQLite 文件和写入时创建的锁均为 root:wheel 0600，新辅助程序为 root:wheel 0550。wwwonly 不能直接执行辅助程序，nobody 不能调用 snapshot 和 interfaces。root 与 Web 服务的快照相同 |
| 路由与 ACL | Settings 临时账号登录后 `/ui/external_nat` 为 200，页面引用新 Settings API。旧 UI 路径由原生权限处理返回 302 到根目录。新 Read 请求旧 status 路径为 403，仅持旧 Read 请求新 status 也为 403。新旧 Read 账号的 naming 脚本复验结果为 200、403、403。新权限分别访问 Settings 和读取 API 为 200，交叉请求为 403。宽权限下的路径检查用 CLI 夹具验证 |
| 接口与 PF | 授权前和撤权后 interfaces 均为 403 LocalDenied。授权后双栈静态地址均为 Ready，普通与临时 SLAAC 及混合寿命通过。重启及全局重载后两个尾部调用点均为 `external-nat`，验空成功。实验管理员手工加载静态规则对，探针 Match、冲突 Clear，撤掉夹具后再次验空 |
| 回归 | 来宾 SQLite、GET、configd、路由、接口和 PF 夹具及外层 HTTPS 脚本通过。11 份共用样例的 62 个请求路径及 107 个 Anchor 字段已静态核对，未与 Controller 联调 |

本轮仅验证全新安装，不支持从旧预览包原地升级。以下旧版本记录使用各自实验时的名称，不能作为当前命令或路径使用。

## 0.2.2 审查修正及本地隔离复验

2026-12-25。本机断网 Linux 容器，仅回环，无默认路由。QEMU TCG 运行 OPNsense 26.7 CE Nano amd64，三张模拟网卡均为 restrict=on，WAN 为 vtnet0，管理 LAN 为 vtnet1，OPT1 为 vtnet2。仅在容器回环转发管理 HTTPS，串口核对证书，使用一次性账号。未使用 Incus、真实网关、生产凭据或 Controller。

在来宾执行 make check、make package、pkg add -f 和 pkg check -s。最终包 SHA-256 为 `f2f18115b88d2962b87f19b01747f9b0a1b6d183eae855060d39da0d11b8c644`。串口导出后摘要相同，包内 18 个 src 文件与工作树一致，辅助程序 root:wheel 0550。用同轮早期构建初始化并启用旧名称，验空后替换为新名称构建，SQLite 保留 revision 1、挂载开启、WAN 读取关闭。

| 范围 | 本轮证据 |
| --- | --- |
| R01 运行换绑 | 原 WAN 地址 10.40.0.2，OPT1 地址 10.77.3.1。写入实验待办后通过原生 `configctl interface apply` 交换两者。串口确认 XML 仍指向 vtnet0，vtnet0 已持有 OPT1 地址，vtnet2 持有原 WAN 地址。待办期间和换绑后 HTTPS 均为 503 EvidenceIncomplete，无接口数据 |
| R02 挂载与改名 | Anchor 尚不存在时定向查询会报错，改为先查名称清单。管理员在首次加载新名称前注入 otherPlugin 规则，全局重载后两类主调用均为 0，两条规则仍在，验空失败。撤掉夹具后正常重启，旧名称消失，`external-nat` 两处尾部调用唯一，验空成功。空挂载再次重载仍通过 |
| R03、R06 管理员规则 | 来宾 vtnet0 加入 uplinks。针对 8443，组规则为 Unknown 并阻止，直接设备的 rdr pass、rdr log 均为 AdminConflict 并阻止。三种规则换为 8444 均为 Clear。主转换还原后探针 Match。只比较读回，无映射写入 |
| R04、R05 调用与证据 | 实际增加重复主 rdr 调用点时探针 Unknown、保留两条规则并阻止。复原并撤掉夹具后验空成功。缩进与绝对路径重复、局部不可读和两轮清单变化用来宾 PHP 夹具验证，错误目标 .11 与明确冲突仍可见，覆盖为 false |
| R07–R09 接口响应 | 来宾 PHP 夹具验证 6rd 隔离、采集中切换 6to4、错误信封、对象冒充列表、缺字段、异常属性、第二次采样时间。HTTPS 双栈静态地址均 Ready，普通及临时 SLAAC 标志通过。::18/80 的首选寿命两轮分别为 Finite 594 和 592 秒，有效为 Infinite，串口 ifconfig 对后者仍显示 0 |
| R10 授权和回归 | 本地授权前及撤销后为 403 LocalDenied，授权后 200，Settings 越权 403，非法查询 400。来宾 SQLite、GET、configd、PF、接口夹具和外层 M1.2 HTTPS 回归通过 |

**复审补验。** 同一预览版本先验证同名抢占及重启，再修正读回与响应校验，重新构建上列最终包。最终来宾中手工加入 IPv6 BINAT 后，`pfctl -Psn` 的最后两项依次为 rdr 调用点和 BINAT，验空仍成功，IPv4 候选冲突为 Clear。主转换还原后重跑接口组、pass 和 log 规则测试。来宾 PHP 夹具另验 `../external-nat` 引用、两轮都含两条相同错误规则时保留两条、静态 Ready 空列表拒绝。重跑静态双栈、混合寿命、权限、SQLite、configd、GET 和接口测试。上述同名抢占与系统重载的证据来自补验前构建，挂载钩子和 PF 读取命令保持不变。

本轮未验证实际隧道、PPPoE、并发加载的所有交错或端到端业务转发。跨独立 Anchor 引用由管理员排除。以下为旧版本实验记录，挂载名称及非空重载行为以 0.2.2 为准。

## 0.2.1 双栈辅助程序与升级复验

[逐址 ioctl 实验](../experiments/ipv6-ioctl/README.md)发现，首选寿命有限而有效寿命无限的地址可能被命令行文本显示为 vltime 0。0.2.1 统一由 [ifprobe.c](../net/external-nat/contrib/ifprobe.c) 读取内核接口事实并输出单个 JSON 对象，已移除插件内的文本解析与命令调用。下文 0.2.0 的 IPv6 限制仅记录当时行为。

本地断网 QEMU TCG、OPNsense 26.7 Nano amd64。此次 wan 为 vtnet1，管理口为 vtnet0。外层只有回环，HTTPS 按串口核实自签证书。没有使用 Incus、真实网关、生产凭据或 Controller。

| 范围 | 实测结果 |
| --- | --- |
| 独立采集 | vtnet2 的 IPv4 /27、/32 和 IPv6 /80 正确，IPv6 启用前后分别返回 false 和 true。模拟拔线、恢复和管理停用分别返回 Down、Up 和 Down。lo0 不判 Up |
| 设备身份 | 两个 epair 依次使用名称 sample0，索引分别为 9、11。名称移走时查询退出 1。PHP 夹具验证同轮索引变化导致拒绝采信 |
| 构建与安装 | make check、make package、pkg add 与 pkg check -s 通过。原生构建树在来宾编译，包内辅助程序属 root:wheel、模式 0550。包内 18 个 src 文件与源码一致，辅助程序与来宾安装的二进制一致 |
| 0.2.0 升级 | 保留 revision 2、容量 0、挂载启用、WAN 读取授权。配置 XML 摘要未变，控制台确认空挂载 |
| 受限 HTTPS | 静态 10.40.0.2/24、2001:db8:2::1/64 均为 Up、Ready、完整。静态 IPv6 返回六项 false、两项 Infinite。双栈查询同见普通和临时 SLAAC，temporary 分别为 false、true |
| 混合寿命 | ::18/80 设置首选 300 秒、有效无限。串口 ifconfig 显示 vltime 0，接口响应为首选 Finite 294 秒、有效 Infinite。重新构造后两轮跨秒断言通过 |
| 链路与故障 | QEMU 断开 WAN 时仍有地址，HTTPS 两族均 NotReady 且不完整。恢复后临时添加的实验地址已消失，重新注入后复测。暂时移走辅助程序返回 HTTP 503 EvidenceIncomplete，恢复后正常 |
| 权限与回归 | wwwonly 不能直接执行辅助程序，nobody 不能调用 configd。仅 Settings 的账户查询被拒绝，Read 在撤权后为 403。SQLite、GET、configd、PF 夹具、单族过滤及非法请求复验通过 |

最终实验包 `os-external-nat-0.2.1.pkg` 的 SHA-256 为 `5155aa8a97c6a14e34dd317c2e972d948d573d7f8b95340daa8f499f2b350f5d`。两次读取之间无法排除同名同索引的瞬时重建。尚未覆盖动态 WAN 就绪、PPPoE 或其他补丁版本。`addressFacts`、`profiles`、`apiVersions`、`cleanupVersions` 保持为空。没有映射写入或自动修复。

## 0.2.0 原始实验边界与结果

本地断网容器仅有回环、无默认路由。QEMU TCG 内运行校验过发布摘要的 OPNsense 26.7 CE Nano amd64。三块 virtio 网卡使用受限用户网络。客户端经容器内回环访问实验 HTTPS，先在串口核对证书。无 Incus、真实网关、生产凭据或 Controller 参与。

先装 0.1.4，确认名称未占用，初始化并启用挂载。重启后 revision 1、容量 0，两个尾部调用点各一个，子规则均为空。用同系列插件构建树执行 make check、make package 和 pkg add，升级 0.2.0，再重装最终构建复验。依赖 php85-sqlite3 8.5.8。最终实验包 SHA-256 为 `11336e2bca6e3757c69a2006b0a33e418066a1fad9a9679f4cfa99fadb5d3c79`，串口传出后与来宾一致，18 个安装源码文件与工作树一致。实验期间升级前后至测试结束的两次 `config.xml` 摘要相同。

## PF 对照

串口直接读取 `pfctl -Psn`、`-Psr` 和 `-a externalnat` 的两类子规则。仅实验管理员在一次性来宾注入规则。包内比较器连续两轮核对，实验探针单独传入静态样例作为预期。匹配、冲突、归属风险分别判断。

| 实验输入 | 实际结果 |
| --- | --- |
| 两条精确规则，8443 到 10.50.0.10 的 443 | Match，2 条。数字端口、标签、quick、状态与串口相符 |
| 保留标签，两条目标改到 10.50.0.11 | Different，读回实际 .11，阻止开放 |
| 仅撤去正确规则对的过滤规则 | Missing，保留 1 条转换，阻止开放 |
| nobody 直接读 PF | Unknown，运行与冲突均不完整，阻止开放 |
| 改为 otherPlugin 的标签和标记 | Different，anchorRisk 为 true，探针执行后陌生规则仍在 |
| 主 rdr 尾部重复注册 | 串口读到两个调用点，Unknown，保留两条子规则，阻止开放 |
| 更早的管理员直接 rdr 占用同一入口 | 子规则仍 Match，AdminConflict 阻止开放。改为 8444 后 Clear |
| 管理员目的改为 (vtnet0) | 冲突 Unknown，阻止开放。夹具验证同类条件在明确不同端口不阻塞该入口 |
| 从正常规则对执行一次系统 filter reload | 重载前后均 Match，两处尾部调用点及两条规则均在。未执行插件补载 |
| 无任何声明的预览包执行 inspect-anchors | 样例规则及陌生规则均不能验空。由实验管理员移除夹具后 emptyVerified 为 true |

系统重载在首个 0.2.0 构建上执行。最终包复验了匹配、缺失、改写、无权读取、同名占用、重复调用、管理员冲突、复杂条件及空挂载。位置异常、嵌套、额外副本和采样间变化另用 PHP 夹具验证。指令失败或不认识的条件都不能证明撤销。双读不保证原子快照，也不证明所有者身份。管理员仍需独占预留名称和标签。尚无声明、写入或端到端转发验证，未提供完整 observe。

## 受限接口查询

- 仅 Settings 账户请求 interfaces 为 403。Read 在升级后默认 403，显式授权后 200。查询 lan、重复键和对象冒充数组均为 400。单族只返回一族，双族按请求顺序。nobody 调用 configd 被拒绝。
- 旧库首次授权从 revision 1 到 2，撤销到 3，旧版本请求被拒绝。最终构建重新授权到 4，撤销到 5 后返回 403。挂载保留，容量仍为 0。SQLite、GET、Settings、configd 及能力回归通过。夹具另验采集中撤权、地址变化、断链和非连续掩码。
- 控制台和 HTTPS 同见 wan 的 vtnet0、Up、IPv4 Ready、完整和 `10.40.0.2/24`。IPv6 单独为 Unknown、complete=false。profiles、addressFacts、apiVersions、cleanupVersions 均为空。

| IPv6 样本 | 内核输出和 HTTPS 对照 |
| --- | --- |
| 2001:db8:8::/64 的普通与临时 SLAAC | 同为 autoconf，temporary 分别为 false 和 true。最终一轮两者寿命均从串口的 14161 / 86161 秒变为 API 的 14159 / 86159 秒 |
| ::12 弃用 | deprecated=true，首选 Expired 0，有效 Finite，从 1560 到 1558 秒 |
| ::16 任播 | anycast=true，未打印的寿命为 Unknown |
| ::14 检测中 | 首轮 DAD 期间串口 tentative 与 API true 一致。检测结束后最终包对无标志依据的行返回 null |
| 静态地址、链路本地地址 | 无寿命时不推断无限，缺少标志读取依据时各标志为 null |

未实测 duplicated、detached、明确无限寿命、PPPoE 或接口重建。`ifconfig -L` 无法单凭省略字段确认所有属性，动态 IPv6 能力保持关闭。后续双栈阶段再验证逐址内核读取和设备重建。静态 IPv4 可继续 M1.4 验证。
