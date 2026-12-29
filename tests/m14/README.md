# M1.4 本地隔离复验

仅在可销毁的 26.7 CE Nano amd64 来宾执行。测试会改动实验室的声明和 PF。禁止使用真实网关、带外部路由的网络或可复用凭据。[结果和限制](../../docs/m1-validation.md#m14-最小写入闭环)单独记录。

## 准备

- QEMU 外层无默认路由，接口只有 lo 与 wan0。wan0 持有 10.40.0.1/24 和 10.40.0.3/24，经 10.40.0.2 路由到 10.50.0.0/24。管理链路用 restrict=on，仅将外层 127.0.0.1:8443 转往 192.0.2.1:443。
- 来宾主机名 OPNsense.internal，vtnet0/1/2 分别为 wan 10.40.0.2/24、lan 192.0.2.1/24、opt1 10.77.3.1/24，实验 MAC 为 52:54:00:00:77:00 至 02。实验 WAN 允许私网地址。管理员设置 quick 拒绝 10.40.0.3 的入站 TCP。检查管理端和 PF 规则没有占用测试端口、external-nat 或 enat_ 标签。
- 后端独立网络命名空间 10.77.3.2/24 持有两个 /32 地址 10.50.0.10 和 10.50.0.11，到 10.40.0.0/24 经 10.77.3.1。三个监听分别向新连接返回一行 A、A2、B。来宾执行 `route add -net 10.50.0.0/24 10.77.3.2`，用 nc 先直连核实三个应答。
- 按串口指纹核验来宾 TLS 证书。外层 /run/extnat 为私有易失目录，lab.crt 为已核验证书。read.netrc、settings.netrc、write.netrc 为临时账户文件，分别只授予 Read、仅 Settings、Read 加 Write，主机名 OPNsense.internal。不要输出内容。
- 外层需要 bash、curl、jq、ip 和 socat。外层和来宾均保留仓库中 tests/m14 与从 Controller 基线 `42d4ef6` 取出的 `contracts/gateway/v1/examples` 的相对位置。来宾另备与 26.7 匹配的插件构建树和本项目 net/external-nat。以下命令从各自构建树根目录执行。

## 建库与样例

在新来宾 sh 执行。第一次防火墙重载由管理员明确执行，先核对无其他待应用修改。

```sh
export ENAT_DISPOSABLE_LAB=1
(cd net/external-nat && make check && make package && pkg add work/pkg/os-external-nat-0.3.4.pkg)
pkg check -s os-external-nat
admin=/usr/local/opnsense/scripts/external-nat/admin.php
php "$admin" initialize-new
php "$admin" enable-anchors 0
php "$admin" allow-wan-read 1
configctl filter reload
php "$admin" inspect-anchors
```

在外层设置 `export ENAT_DISPOSABLE_LAB=1`，运行 `bash tests/m14/lab.sh denied`。无授权时 check 和 apply 均须拒绝。也可在最后收回授权后执行。

来宾执行 `php "$admin" allow-static 2 10.40.0.2 10.50.0.10 8443:443,8444:444`。数字 2 仅适用于以上新库顺序，其他情况从最新 status 核实。由管理员另存一条拒绝 WAN 来源 10.40.0.99 的规则，保持未应用。保存配置摘要，确认主规则中尚无该来源。外层依次执行以下测试。

```bash
export ENAT_DISPOSABLE_LAB=1
for scenario in cycle lost batch pair keep pair bulk pair; do
    bash tests/m14/lab.sh "$scenario" || break
done
```

最后一次 pair 留下两条映射。先检查两条均为 Match，再在来宾仅保留 8443 的两条规则，模拟另一个入口丢失。任一检查失败都应停止。

```sh
pfctl -a external-nat -Psn | grep 'port = 8443 ' > /tmp/first.pf
pfctl -a external-nat -Psr | grep 'port = 443 ' >> /tmp/first.pf
test "$(wc -l < /tmp/first.pf | xargs)" = 2 &&
    pfctl -a external-nat -nf /tmp/first.pf &&
    pfctl -a external-nat -f /tmp/first.pf
```

外层执行 `bash tests/m14/lab.sh missing`，确认删除没有补开缺失入口。核实配置摘要和草稿均未变化。

## 复审故障

仅在同一隔离来宾、静态授权有效且验空后执行 `php tests/m14/confirm.php`。夹具拦截最终成功落盘后的一次、连续两次或连续三次读取，再拦截一次实际加载调用。逐次核对当次 apply 的 effects、持久记录和 PF 读回。

| 连续读取失败 | 当次回执中的停撤副作用 | 核实结果 |
| --- | --- | --- |
| 一次 | 两项均无 | 复核成功，保持 Active 与 Match |
| 两次 | RecoveryBlocked、WithdrawalVerified | 停止已落盘，规则已撤净，保留成功历史 |
| 三次 | 仅 WithdrawalVerified | 先撤 PF，仍报告风险，新实例读取临时标记后补记停止 |

加载失败后同批后续项拒绝，下批独立项可成功。每组结束显式删除。

- 目标改写时先执行 pair。只在来宾专用 Anchor 的 8443 转换与对应 443 放行中把 10.50.0.10 改为 10.50.0.11，保留原标签和另一对规则。用 pfctl -nf 检查，限定 Anchor 加载后读回，再执行 drift、bulk。前者验证偏差保留和流量隔离，后者统一删除。
- 同标签重复转换用单独一轮 pair。在 8443 的 rdr 前额外插入一条同标签、同入口但指向 10.50.0.11 的转换，检查语法后载入专用 Anchor，执行 duplicate、bulk，验证先出现的 B 不会被后出现的 A 覆盖。
- 混合偏差使用独立一轮 pair。按上述目标改写场景额外放入一条不符合受管格式的规则。执行 mixed 检查已知偏差及删除登记，之后仅移除实验插入的未知规则，再执行 bulk。
- 在 pair 后仅给测试来宾添加 WAN 分配待定标记并执行 uncertain，验证单删不影响 8444。移除测试标记后复核。
- 改绑时先执行 pair 并记下版本。仅在可销毁来宾变更逻辑 WAN 绑定。使新设备尚未就绪，检查 observe 的 Paused、旧规则撤净。使新设备就绪，再观察独立操作完成后的版本与 PF 设备。逻辑版本保持不变，实际入口换版。恢复来宾配置后验空。

## 中断与核清

仅在已验空、授权仍在、没有其他写入的同一隔离来宾运行一次。使用 root 私有目录。该夹具不随插件安装。来宾 sh 执行以下第一段，等 ready 写完再核实进程。

```sh
d=/root/m14-stop
umask 077
mkdir "$d" && mkfifo "$d/fifo"
( exec 4>"$d/fifo"; while [ ! -f "$d/go" ]; do sleep 1; done; cat "$d/input" >&4 ) &
php tests/m14/interrupt.php >"$d/testlog" 2>&1 &
parent=$!
```

```sh
read owner child rev < "$d/ready"
echo "$owner $child $rev"
ps -p "$parent,$child" -o pid,ppid,state,comm
procstat -f "$child" | grep -E 'external-nat.lock|fifo'
```

确认父进程是刚启动的夹具，子进程是等待 FIFO 的 pfctl，描述符 3 对应操作锁。仅终止本次夹具父进程。

```sh
test "$parent" = "$owner" && test "$(ps -p "$child" -o ppid= | xargs)" = "$parent" && kill -9 "$parent"
ps -p "$child" -o pid,ppid,state,comm
```

外层立即运行 `bash tests/m14/lab.sh busy <ready 第三列版本>`。确认 503 后在来宾执行 `touch "$d/go"`。等待旧子进程退出，用 `pfctl -a external-nat -Psn` 和 `pfctl -a external-nat -Psr` 确认迟到规则确实到达。外层运行 `bash tests/m14/lab.sh recover`，检查观察触发撤净，显式删除完成，8443 新连接不通。

最后用 `php "$admin" inspect-anchors` 验空。复核主规则仍无草稿。可再次运行 pair，再由实验管理员明确重载主防火墙，检查草稿此时才生效，并用 keep 核对保留项。显式撤回静态授权 `php "$admin" deny-static <最新版本>`，核实容量归零。清理本次来宾、网络和临时凭据。
