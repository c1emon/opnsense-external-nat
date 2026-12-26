# M3 单网关设备实验

仅限全新可销毁的本机 Docker 容器。禁止连接生产、Incus 或业务网。使用 [M2 网络](../m2/README.md)和[分阶段判据](../../docs/m3-device.md)。控制台负责本地服务调用，无 Controller 进程。与 Controller 联调时只复用建机、探测和经约定的故障动作，写请求全部交还 Controller。

## 从空白磁盘启动

在仓库根目录执行。需要本地 Docker、tun、同级 Controller v1-d2 examples、已保存的最终包和官方 Nano 压缩镜像。构建工具镜像时不提供仓库或来宾数据。start 校验两个摘要，拒绝同名容器，从压缩镜像解出独立磁盘。仅增加 NET_ADMIN 和 tun，管理转发只监听容器内回环，无宿主挂载。没有默认路由。

```sh
tests/m3/lab build
tests/m3/lab start /path/to/OPNsense-26.7-nano-amd64.img.bz2
docker exec -it enat-m3-067 sh -c 'stty -echo && exec nc -U /lab/console'
```

全程保持本机 Docker context，不设置 DOCKER_HOST。独占串口，不记录登录。登录进入选项 8 后执行 sh。每次启动均执行下列命令。核实版本、主机、LAN/WAN 绑定及 MAC。Ctrl-C 结束 nc 保留 sh 后用 `docker exec enat-m3-067 ./certificate` 以 OPNsense.internal 验证 127.0.0.1:9443 的证书与串口一致，只传递公开证书。正式联调前另按 M2.2 创建专用 CA 和最小权限账户。

```sh
stty cols 1500
export ENAT_DISPOSABLE_LAB=1 ENAT_EXAMPLES=/mnt/examples
mount -t cd9660 /dev/cd0 /mnt
hostname
pkg query %v opnsense
ifconfig vtnet0
ifconfig vtnet1
openssl x509 -in /usr/local/etc/lighttpd_webgui/cert.pem -noout -fingerprint -sha256
```

仅首次初始化，在确认 WAN 为 vtnet1、默认 DHCP、无同名库、包和 Anchor 后执行。prepare 必须完成 Full、Ready、revision 1 验空，授权提交至 2，无风险并直读 A、B。失败先定位阶段，不重放初始化。

```sh
php /mnt/wan.php && ifconfig vtnet1 inet 10.40.0.2/24 && sh /mnt/prepare
```

断开 nc 保持 sh，外层用 `docker exec -it enat-m3-067 sh` 进入 /lab。一次只运行一个串口工具。先 `./run empty; ./pf-console empty; ./probe closed`。probe 检查新 TCP 连接，8444 和两条 VIP 直连始终应失败。负向结果须结合 PF 和后端可达性判读。下列步骤任一失败即停止，异步巡检完成前只轮询只读断言，不重复写入。

## 重启序列

需要区分启动与关机前的巡检时，在来宾执行一次 `sh /mnt/sample-install`，仅本实验盘增加两个只读采样钩子。每次重启前清空旧采样文件，重启后检查 /root/m3-early 与 /root/m3-start 的 revision、阶段、重试到期时间、事件数和 PF 行数。PF 读取失败记为 null，不能当作空。采样点之间无法排除瞬时开放。钩子随 VM 销毁。

重启均在来宾 sh 用 shutdown -r now，观察 early、start，重新登录、挂载，保留原库。VNET 不持久，每次在首次直接核查后用 ./run backend 重建。same 比对保存的完整记录与事件。pending 和 deleting 直接在持锁实验库写入规定的故障状态并清空 Anchor，立即重启，若抢先被巡检核清则该轮无效。不是断电实验。

| 重启前 | 重启后首次检查 | 后续 |
| --- | --- | --- |
| ./run create live save，./probe A | ./run same，./pf-console rules | ./run backend，./probe A |
| ./run pending，./pf-console empty | ./run failed，确认退避和空 PF | ./run backend，等待周期巡检，./run retried，./probe A |
| ./run port inspect，待 ./run event save | ./run same event | ./run backend，./probe closed，./run delete resume empty |
| ./run create live deleting，./pf-console empty | ./run empty，./pf-console empty | ./run backend，./probe closed |

## 失联、故障和清理

所有动作在实验室执行。每次注入前核实 live 或 empty 前置。inspect 仅排队，给巡检留出运行时间。主动通知与等待分钟任务分开取证。

- 失址用 ./run loss inspect，核对 paused 和空 PF。./run return inspect 后等 live 和 ./probe A。断链在外层 QEMU monitor 执行 set_link w off 和 set_link w on，按同样步骤核实。
- ./run missing 后不发请求，先核实仅余 rdr，等待自动修复并复测 A。./run orphan 仅留 pass，应 stopped 且 PF 撤净，显式 restore 后再检查 live。
- ./run wrong 后立即 ./pf-console rules 和 ./probe B，再等待巡检。./run drift、./pf-console empty 和 ./probe closed 核对保留 A、B 偏差已撤净。若巡检抢先处置，不能宣称实测 B 转发。单纯目标错误不产生独立端口违规事件。
- ./run revoke grant 保持停止，再 ./run restore live。./run busy 在持锁期间检查快照和 observe 拒绝。事件用错端口单独注入。resume 丢弃第一次返回，重读后验证旧版本和已消失 ID。
- 仅设备单测在仍有 m-a 时 ./run delete。联调必须由 Controller 清理。执行 ./run empty、./pf-console empty、./probe closed，再从来宾用 admin.php status 和 mappings 核实健康、占用、风险、事件与覆盖。不可逆退役仅在最后的专用轮次执行。
- 来宾关机后在宿主运行 `tests/m3/lab destroy`。故障中止、不能核清时直接销毁隔离容器，记录未验空。不会删除源包、镜像或其他容器。

## 诊断补充

联调时仅在唯一记录符合 M2 的 A:443、WAN 8443 静态元组时按真实 mappingId 注入 missing、orphan、wrong、port。不要在联调期间使用单测的声明、授权和事件写入命令。单侧进程中断实验在验空后单独执行，暂缓分钟任务，结束再验空。该历史脚本会改变并清除授权。

```sh
php -r '$w=fopen("/var/run/external-nat.worker","c+"); if(!flock($w,LOCK_SH))exit(2);passthru("php /mnt/p3/lab35.php",$code);exit($code);'
```

- Pending 和 Deleting 重启前按上文启用采样。重启后用 `php /mnt/check-boot.php` 比对原状态及启动结算。另核对两份原始采样中 rules 均为 0，不能以 null 代替。若恢复过快，以启动采样与当前状态分别记录，不倒推中间状态。正常巡检在 /var/cron/tabs/root 每分钟触发一次。
- 503 专项在验空后按 [P2 HTTPS](../p2/README.md#https) 准备来宾私有、退出回收的 read 账户提供器。运行 `php /mnt/m3/contention.php`，仅对本机证书校验通过的 HTTPS 执行读取，检查独占锁前、中、后响应。结束单独确认账户已回收。不要把辅助文件、口令或认证对放入介质或仓库。
