# P8A.1 隔离设备测量

使用全新、独立、无外网的 OPNsense 26.7 CE Nano amd64 来宾，限一次性实验授权。沿用 [6d](../m4a6/README.md) 的三块网卡、MAC、只读介质和串口。在专用实验 WAN 上保持 vtnet1 的 10.40.0.2/24 与 fd40::2，不添加第二个 IPv4 地址。固定后端使用独立 VNET。无 Controller、LB、生产网关或常驻项目参与。不要在已有配置或已有库上运行。

## 准备

在宿主插件仓库准备与 6d 相同的 Mk、Templates、产品源码、tests/m4a2、m4a3、m4a5、m4a6 及 tests/support/common.php。将以下夹具与之合并到同一份测试树。来宾 PHP 不要求有 tokenizer，[prepare.sh](prepare.sh) 用本地禁网容器生成带计时的库文件。只需带生成物与下列脚本，别将它们打入产品包。

```sh
stage=$(mktemp -d)
mkdir -p "$stage/tests/p8a1"
cp tests/p8a1/{backend.sh,echo.php,device.php,contention.php,native.php,timing.php,kdump.php} "$stage/tests/p8a1/"
sh tests/p8a1/prepare.sh "$stage/tests/p8a1"
```

核对传入来宾的介质摘要，解到 `mktemp -d /tmp/p8a1.XXXXXXXX` 建立的目录并进入。确认来宾身份、接口和版本相符。从串口的 sh 执行以下步骤。默认候选与实验包分别构建、安装、校验和验空。任一步失败先停并核对现场。

```sh
export ENAT_DISPOSABLE_LAB=1 P8A1_MODE=plain
sh tests/m4a6/build.sh
sh tests/p8a1/backend.sh
d() { php tests/p8a1/device.php "$@"; }
d empty static 0 8
```

[设备夹具](device.php)参数依次为操作、static/dynamic/mixed、预置数 0/10/50/100/500、单批数 1～8。第 i 项从 0 编号，WAN 的 TCP 20000+i 转到 10.92.0.40 的 TCP 30000+i。混合模式偶数项 Dynamic。每次配置额度与授权端口数均为预置数与批量之和。只对本实验地址授权。每组先确认空库、空授权、无风险、双父级调用点和空子锚。

后端一次监听 30000～30507 共 508 个 TCP 端口。容量探测先做 100 + 8，核对新旧入口、锁等待、资源余量与清理结果后再决定是否进入 500 + 8。遇到超时、旧入口误通或清理不确定时停止扩量。

## 操作

同一组的配置、预置、测量、撤销与清理使用相同参数。例如以下 0/8 组。按需在同一配置下重复 create 至 delete。每步单独核对结果，出现锁忙或不确定回复先重读状态和实际规则，不能盲目重放。

```sh
d configure static 0 8
d check static 0 8
d create static 0 8
d update static 0 8
d queries static 0 8
d inspect static 0 8
d delete static 0 8
d clear static 0 8
d empty static 0 8
```

- 非零预置数在 configure 后执行 seed，在最后一次 delete 后执行 drain。按每批至多八项建立、清除存量，耗时单列。检查原有端口在新增和删除后仍能收到新流。
- Dynamic 和混合组在 configure 后执行 warm。若 ready 为 false，保持实际地址连续可用，满 60 秒后再次 warm，确认 ready 为 true 才开始。只测试地址已稳定的开通。无法证实回调后已完成重算时不能判成功。单次重算可能让锁，使用小批量。
- WAN 从 10.40.0.1 使用独立源端口发送 15 个可打印 ASCII 字符加换行。每次换唯一标记，核对原样回显和 `/tmp/p8a1.receipts` 中的目标端口与标记。负例先核对路由和邻居，确认未建连且无收据。旧连接和直接后端检查不计入。
- 用 `P8A1_MODE=trace php tests/p8a1/device.php create static 0 8` 单独采集函数分段。[native.php](native.php) 对照已安装的实验资格及测量目标源码摘要，再将变换文件和未变库复制到私有临时目录。plain 直接使用安装库。两种模式均保留前后校验，计时不包含这些校验。指标同[离线说明](README.md)，另分 PF 预检和加载。afterReply. 标识进入回调之后才开始的调用。嵌套总时长不可相加。
- 独立的并发组在 configure static 0 8 后运行 `/usr/local/bin/flock -s -w 15 /var/run/external-nat.worker php tests/p8a1/contention.php`，用共享锁排除巡检 worker 干扰。子进程实际创建八项，父进程在启动后约 1、2 秒读取本地快照。返回后检查实际入口和新流，再显式 delete、clear 和 empty。该组不测 HTTP。

## 系统调用复核

在独立的已配置空组执行。预留临时盘空间，确认没有同名文件。每次跟踪使用新文件，读取结果后删除。不要传出原始跟踪。

```sh
ktrace -it acn -f create.ktrace php tests/p8a1/device.php create static 0 8
kdump -T -f create.ktrace | php tests/p8a1/kdump.php
```

[统计脚本](kdump.php)用 NAMI 中的 p8a1.begin/end 圈定测量窗口，主 PHP 进程按成功打开的文件描述符归类 fsync 和 fdatasync。输出微秒。对本夹具使用的命令按同 PID 最后一次 ARGS 至 _exit 统计，timeout 包含被执行程序，不能重复累加。核对 windows、syncErrors、未归因项和命令总数。仅 `--whole` 包含测量外的验空等操作，不能与分段数据混用。ktrace 本身影响耗时。

[P8A.3](../../docs/p8a3.md) 起，ifprobe.pair 每次成功返回两次接口观测，和旧版 ifprobe.interface 按观测数对齐。ifprobe.local 单列。并发 pfctl 的进程耗时彼此重叠，不能累加为请求耗时。用 plain 比较端到端时间，用 trace 的 StaticAnchor::read 比较完整读取耗时。

最后删除全部实验映射和授权，独立执行 admin.php inspect-anchors 验空，核实收据和负向新流。关停并销毁来宾及后端，清除临时网络、介质、跟踪和工作目录，复核常驻实验室。
