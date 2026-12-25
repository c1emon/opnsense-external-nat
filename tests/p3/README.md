# P3 隔离验证

沿用 [P2 隔离环境](../p2/README.md)，只在一次性来宾或无网络 root 测试容器执行。ENAT_EXAMPLES 指向只读 Controller 同版样例目录。

```sh
set -e
for t in tests/p21/policy.php tests/p2/unit*.php tests/p3/{confirmation,incident,journal,readback,recover,rollback}.php; do
    php "$t"
done
```

上述循环使用支持花括号展开的 shell。journal 需要能启动和终止本测试创建的 PHP 子进程。readback 只在测试进程的命名空间模拟已提交后的文件权限读取失败。

按 P2 方式安装当前实验包，必须使用全新的实验库。在空 Anchor 挂载后给 vtnet1 添加 10.40.0.2/24 和 10.40.0.3/32，设置 ENAT_DISPOSABLE_LAB=1。运行 php tests/p3/lab31.php 将在隔离来宾真实写入 9443 错误端口并产生不可自动解除的严重事件。务必最后运行，验空后销毁实验实例，不要复用该库。启动热日志和原生配置回退实验边界见[实验记录](../../docs/p31-validation.md)。

## P3.2

使用另一个全新隔离实验库。增加本地 inspection.php，验证启动禁开、状态不变、候选变化后恢复、局部查询、读取失败及冲突撤销。在来宾通过原生 cron 重新生成配置后，确认每分钟运行固定的 external-nat inspect。先按 P2 设置临时别名，再运行 php tests/p3/lab32.php。脚本通过来宾内部服务接纳声明，删除和恢复实验别名，仅直接读取 SQLite 等待新结论。测试未完成时先核对状态，禁止直接重新初始化数据库。

## P3.3

本地追加 repair.php。在 P3.2 验空来宾按相同方式安装 0.5.3，运行 lab33.php。该脚本只在可销毁来宾操作专用 Anchor，暂缓自动巡检以验证独立修复之前的中间状态。重启对照使用 boot33.php prepare，要求虚拟 WAN DHCP 为 10.0.2.15。正常重启后先恢复测试环境变量，运行 boot33.php verify，只读比对重启前保存的声明和内核 PF。清理前确认没有其他声明。

## P3.4

本地追加 retry.php，模拟时钟与设备，不修改主机时间。隔离来宾保持 DHCP 10.0.2.15，确认无存量后安装 0.5.4，运行 lab34.php。脚本只替换测试进程的首次实际加载子进程，故意返回失败。未修改系统 pfctl。随后仅轮询 SQLite，等待原生 cron 及实际工作进程按时重试，核实 PF 后清理。

## P3.5 集成

本地 root 测试容器按以下方式运行，默认要求同级 Controller 的样例或指定 ENAT_EXAMPLES。来宾专用文件不在此循环中。

```sh
set -e
for t in tests/p21/policy.php tests/p2/unit*.php tests/p3/con*.php tests/p3/[ijr]*.php; do
    php "$t"
done
```

仅在前述已验空的 26.7 Nano 来宾使用 0.5.5。核实 WAN 的两个实验别名、ENAT_DISPOSABLE_LAB、ENAT_EXAMPLES 和 worker 锁文件。以下测试需要独占实验时段，固定中断点期间仅暂缓巡检，生产操作锁照常工作。channel.php 在提交后关闭客户端，验证响应丢失。

```sh
/usr/local/bin/flock -s /var/run/external-nat.worker sh -ec '
    php tests/p3/lab35.php
    php tests/p2/late.php
    php tests/p2/lab25.php
    php tests/p2/lab26.php
    php tests/p3/channel.php
'
```

其他实验参见 [P3 集成记录](../../docs/p3-validation.md)。不可在真实网关运行这些脚本。

跨启动限制单独在一次性来宾执行。在 boot33.php prepare 已保存当前成功行、verify 验证运行一致后，持有 worker 共享锁运行 guard35.php arm，并在释放该锁前正常重启。该脚本在真实实验库置入待核实限制并清空已确认只含该项的专用 Anchor，不写停止结论。重启后先运行 guard35.php verify 确认停止和原成功历史。严禁向保留业务数据的库注入故障。

## 0.5.6 复审修正

上面的本地循环包含 review.php 与 review-anchor.php。前者使用 SQLite 触发器、临时缓存写入故障和模拟设备，后者使用原生解析器及模拟 PF 读取。只在隔离 root 容器或一次性来宾内运行。

来宾按 P2 说明使用全新库构建安装 0.5.6，完成别名配置、启用和协调挂载，确认空 Anchor 后执行以下命令。lab36.php 持有 worker 共享锁，写入未知规则对和 9443 错误端口，留下不可自动解除的严重事件及模拟回退限制。最后核实验空并销毁来宾，禁止复用实验库。

```sh
set -e
php /usr/local/opnsense/scripts/external-nat/inspect.php
php tests/p3/review-anchor.php
php tests/p3/review.php
php tests/p3/lab36.php
php "$admin" inspect-anchors
```
