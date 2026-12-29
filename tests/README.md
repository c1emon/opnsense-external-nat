# 本地回归

[P8A.1 性能采样](p8a1/README.md)独立运行，使用相同的禁网容器。普通回归只做采样脚本的 PHP 语法检查，不以墙钟耗时作为通过条件。

在仓库根目录运行。使用一次性无网络 root 容器，PHP 8.3 CLI 含 SQLite3 和 SimpleXML。宿主仅只读提供插件、测试和同级 Controller 的 v1-d2 样例。临时库和锁在容器内。

```sh
docker run --rm --pull=never --network none --read-only --tmpfs /tmp:rw,nosuid,nodev \
  --cap-drop ALL --security-opt no-new-privileges \
  -v "$PWD/net:/work/net:ro" -v "$PWD/tests:/work/tests:ro" \
  -v "$(cd ../external-nat-controller/contracts/gateway/v1/examples && pwd -P):/examples:ro" \
  -e ENAT_EXAMPLES=/examples -w /work php:8.3-cli-alpine sh tests/run-local.sh
```

[候选准入](local/candidate-admission.php)覆盖独立入口的设备资格、等待后首次开放和显式恢复。[首次挂载](local/management-first-mount.php)验证未注册空库解除停用和确认回退时的 PF 缺席证据。[混合规划](local/mixed-admission.php)验证资格采样次数、Dynamic 候选和加载后的资格变化。[管理状态](local/management-status.php)与 [P8C 控制台](p8c/console.sh)覆盖产品元数据不可读的降级结果。[退役保护](local/retire-protection.php)验证回退、设备事件与不可逆退役的顺序。

[运行脚本](run-local.sh)先检查 PHP 语法，逐进程执行 P2 到 P4 的本地用例和短写变体，再执行 local 下按行为命名的测试。support 存放共用断言、样例加载和模拟设备。新增本地用例放在 local，辅助文件放在 support。来宾脚本保留阶段路径，仅按各自的隔离复验说明运行。

本地回归使用真实临时 SQLite 数据库和设备替身。原生 PF、开机、ACL 与 HTTPS 需要[隔离来宾](p4/README.md)。

[已接纳声明](local/record-profile.php)模拟当前支持集不再接纳 UDP、原授权配置仍可解析的情形。重读后核对旧标签，单独撤销 UDP，保留同端口 TCP，并拒绝重新创建 UDP。[模式校验](local/profile.php)分别检查静态 DNAT 异址和 Direct 同址同端口。1.0.0 使用[候选资格矩阵](../docs/c7-compatibility.md#100-候选构建资格)。

[5g-R1～R4](../docs/m4a5-r1-r4.md) 后禁网 PHP 回归共 77 次。新增注册、重载锁、批量让锁及 Dynamic 确认中断用例。模拟设备使用独立临时文件提供系统锁。

## PPPoE 离线复验

[接口样本](local/dynamic-discovery.php)核对单次采集的实例一致性、配置模式、断链、IPv6CP 和同址恢复、换址重等及 IPv6 首选期限。[撤销时序](local/dynamic-ipv6.php)覆盖部分地址同时进出和整组换址、确认重启后读取失败。[双栈重拨](local/dynamic-redial.php)区分原入口持续匹配时保留版本、断链撤净后分族换版恢复，并验证拒绝包含会话号的三项绑定。使用临时 SQLite 和模拟 PF。

[C 夹具](local/pppoe-probe.c)只提供构造的 netgraph 回包，不打开控制 socket。使用匹配的 netgraph 头文件编译，示例如下。

```sh
cc -Wall -Wextra -Werror -O2 tests/local/pppoe-probe.c net/external-nat/contrib/pppoe.c -o /tmp/enat-pppoe-test
/tmp/enat-pppoe-test
```

本轮在 macOS 指定 OPNsense stable/26.7 的头文件，优化构建和 ASan、UBSan 夹具通过。另用 [FreeBSD 15.1 amd64 base](https://download.freebsd.org/releases/amd64/amd64/15.1-RELEASE/) 的头文件，以 `clang --target=x86_64-unknown-freebsd15.1 --sysroot="$root" -Wall -Wextra -Werror -O2 -c` 分别交叉编译 ifprobe.c、pppoe.c 和夹具。未在设备上链接 libnetgraph、调用内核接口或加载 PF。

## M4A.5f 跨仓回归

在同级 Controller 仓按[联合复验步骤](../../external-nat-controller/docs/m4a5.md#5f-跨仓本地复验)运行。[标准输入输出桥接](support/dual-wire.php)仅接受测试预设的事件，将模拟时间、接口地址和额度变化交给插件处理。HTTP 客户端无法指定测试事件。每个测试使用独立禁网容器，结束时检查声明和模拟 PF 均已清空。

## M4A.5c 和 5d 本地范围

5c 的 66 次运行覆盖[接口采样](local/dynamic-discovery.php)、[连续稳定与反证失效](local/dynamic-poll.php)和[完整授权](local/dynamic-policy.php)。5d 增至 70 次运行，使用[模拟构建](support/sharing.php)、临时 SQLite 和模拟 PF。候选构建仍拒绝 Dynamic 开放。

- [IPv4](local/dynamic-execution.php) 覆盖无址接纳、首次开放、歧义与恢复、同名重建、已有证据复用、删除未决、预写失败后停止及维护清理。
- [IPv6](local/dynamic-ipv6.php) 覆盖两个地址竞争、共享资格、实际额度等待与重算、部分撤权、同址重现、Restore 和目标偏差。
- [混合申请](local/dynamic-mixed.php) 验证跨模式同批占用和计量、资格丢失后清理、未知与确认改绑。[恢复](local/dynamic-recovery.php) 验证同版修复、加载后 Pending 中断、退避换版和确认中断停止。

## M4A.5b 本地范围

仅使用当前 SQLite v10。[存储回读](local/record-v10.php)检查混合声明、实际版本和未决责任，[事务恢复](local/record-recovery.php)核对不支持的格式被拒绝、保存失败回滚及删除中断后的接续。[支持范围变化](local/record-profile.php)验证现有入口在失去资格后仍能清理。

[逐址存储](local/dynamic-storage.php)在临时 SQLite 中验证零入口、同一声明下多址的增减及缺行拒读。[逐址计量与回读](local/attempt-identity.php)使用独立 PF 文本样本，覆盖同版不同地址、撤销及同址换版，以及多项未决责任只占一份额度。旧执行器不得将 Dynamic 声明压成单址或直接写入 PF。尚未验证真实接口、计时、PF 加载或失联跟随。

## M4A.5a 本地范围

本阶段脚本共 60 次运行。[动态契约](local/dynamic-contract.php)用插件解析器读取同级 Controller 的 `discovery` 和 `dynamic-follow` 请求，核对接口查询及 Dynamic 声明省略外部地址的要求。显式地址、空串和 null 均须拒绝。现行 [IPv6 样例](../../external-nat-controller/contracts/gateway/v1/examples/dynamic-follow.json)区分无地址接纳、容量等待、同址重拨保留版本和单址退出撤净后换版重建。`dynamic-ipv4-ambiguity` 验证 IPv4 多址时保留 Active 声明并撤净端点，恢复唯一地址后先等待稳定，再以新版本和新提交时间开放。响应来自离线脚本，未启用插件 Dynamic 能力，也未验证设备或 PF。

## M4A.4 本地范围

脚本共 59 次运行。[共用契约](local/multiple-entries-contract.php)和[批次仲裁](local/sharing-batch.php)使用逻辑额度 4、实际额度 3 的离线样例。[能力开关](local/sharing-policy.php)、[存储恢复](local/record-recovery.php)、[失去资格与恢复](local/sharing-cycle.php)和[PF 标签核对](local/sharing-pf.php)覆盖独立撤销和失败时保留责任。

[平台资格](local/sharing-qualification.php)在测试进程内模拟版本变化、构建不匹配和版本不可读。使用连续两轮 `inspectCycle` 验证空 PF 下仅修复独立入口，使用 `dispatch` 验证删除核清后的等待排序及回执后重算。历史共享测试通过[模拟构建](support/sharing.php)注入资格。当前跨仓测试直接加载候选 VerifiedBuild，能力响应和开放判断都使用插件的版本核对逻辑。

[资格采集时序](local/sharing-sample.php)让版本在首次核对后变得不可读。两个等待项和一个新增项共享同一目标，核对单轮分配与视图的一致性、下一轮资格失效、接纳及重绑前复核，以及接纳后写入 PF 前失去资格时的清理。

[跨仓回归](../../external-nat-controller/docs/m4a4.md#4g-逐项状态与本地联合验证)由 Controller 单独运行，不计入上述次数。它使用逻辑额度 3、实际额度 2 和 [multiple 模式](support/dual-wire.php)，让同一申请的四项操作同时出现已开放、等待和拒绝。模拟资格不会授予真实候选版。

## M4A.3 本地范围

本地脚本包含 51 次运行。[契约](local/ipv6-firewall.php)、[授权与持久化](local/firewall-policy.php)、[PF 规则与接口状态](local/firewall-pf.php)和[偏差、撤回与恢复](local/firewall-incident.php)覆盖六种单入口组合涉及的路径。候选盘和最终盘的设备步骤见[原生联测](../docs/m4a3-device.md)。另由 Controller 通过 [PHP 标准输入输出适配器](support/dual-wire.php)执行[模式切换回归](../docs/m4a3.md)。下节保留 M4A.2 的历史范围。

## M4A.2 本地范围

本轮共 47 次本地运行。0.8.1 候选新增同一共享 Anchor 上 IPv4 回归与 IPv6 事实不明的组合，连续两次观察和重绑不改变 SQLite 版本、声明或 PF，事实恢复后再确认四项。候选包要求 Unsupported 和空 profiles。最终实验包仅在产品、版本和架构匹配时报告 Full，按本地授权过滤组合。[接口事实](local/dual-facts.php)和[本地授权](local/dual-policy.php)验证两族独立取值、地址资格及精确能力组合。[四项闭环](local/dual-cycle.php)与[规则回读](local/dual-pf.php)覆盖单族失址、Unknown、共享 Anchor 保护、实际偏差和重建。原生探针、PF 文本及转发效果见[隔离来宾记录](../docs/m4a2-device.md)。

跨仓回归由 [Controller 的 TestDualStackPHP 和 TestDualStackPHPRebind](../../external-nat-controller/docs/m4a2.md#2e-本地回归) 单独启动，不计入上述次数。[标准输入输出适配器](support/dual-wire.php)只在无网络容器中使用，模拟平台版本、完整设备资格、接口与 PF。请求解析、策略、映射服务和临时 SQLite 走插件实现，退出前检查声明和模拟规则均已撤净。本地模拟不授予设备资格。

适配器与生产脚本共用 MappingService::dispatch。Observe 和 Apply 释放请求锁、送出回执后才按需重新加锁重绑。[本地操作测试](local/operation.php)覆盖回执发送失败和两次加锁间撤权。跨仓测试覆盖另一族事实未知时的稳定性、回执后的 PF 读取失败和下一轮可见的新版本。

## M4A.1 本地范围

[同号回归](local/udp-loop.php)使用共用 56301 样例验证 TCP 单独授权、双协议共存、同协议竞争、丢弃删除回包后重读 SQLite、反向撤销和验空。[策略测试](local/udp-policy.php)覆盖管理员规则与本地授权。[观察测试](local/udp-observation.php)覆盖异协议偏差、失效后的核清和事件的协议归属。[M4A.1 来宾复验](../docs/m4a1-device.md)将实际 PF 文本、新流收发与本地模拟结果分开记录。

## 历史版本

历史实验使用对应版本的源码和测试。复验 0.6.6 可使用 `9eadd6f`。0.6.7 的候选包与最终包参数见 [P4.5 说明](p4/README.md#p45)。当前 `tests/support` 只使用随包提供的 `autoload.php`。P2.1 的独立来宾脚本仍配合 0.4.0 使用，步骤见 [P2.1 验证记录](../docs/p21-validation.md)。

## P7 管理界面

在 `tests/web` 中执行 `pnpm install --frozen-lockfile --ignore-scripts` 和 `pnpm test`。测试使用本机已有 Chromium 或 Chrome，可用 `CHROME_BIN` 指定浏览器。测试依赖仅在本地装载，插件使用系统自带组件。浏览器拦截全部请求并使用本地响应，检查 Volt 静态片段和实际 JS 交互。PHP 回归另测路由、ACL 替身、SQLite、配置事务及模拟设备。两者均不覆盖原生 Volt 渲染、原生会话、configd、真实 PF 与系统重载。

## P8C 生命周期

[操作手册](../docs/p8c.md)。全量测试自动执行 tests/local/lifecycle-*.php。补充运行 `sh tests/p8c/run.sh`，在无网络的 PHP 容器内以安装路径调用 admin.php，宿主仅挂载只读源码。不要在设备上直接运行容器内部的 console.sh。
