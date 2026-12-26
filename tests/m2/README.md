# M2 设备侧联调

[主计划与验收记录](../../../external-nat-controller/docs/m2.md) · [Full 复验](../../docs/p4-validation.md#p46-隔离复验)

仅在无外网、无宿主目录挂载的可销毁 QEMU 实验室操作。使用 OPNsense 26.7 CE Nano amd64 和已验证的 0.6.7 最终包。包 SHA-256 必须为 `1582600436058e8d3a0f05ffd10c5cf48caa3a6d86be0119e82f08f99c81fa4b`，同版本候选构建不可用。禁止接触实际业务网关，禁止绕过 TLS 或 Full 检查。

1. 新来宾确认管理、WAN、后端网络互相隔离。固定实验外部地址 10.40.0.2，后端 VIP 10.50.0.10、10.50.0.11。先验证回程和负向新连接。只在新库启用挂载并手动重载一次。确认声明、风险、占用和专用 Anchor 均空。
2. 设备侧限制 WAN、私网、TCP 和静态单入口，Controller 策略另限目标 VIP 与 443 端口，创建一次性专用 API 账户。串口核对证书和设备身份后才交给 Controller。对照本地状态和远端只读结果。
3. 从此仅由 Controller 创建和撤销声明。来宾独立读取 PF 和实际状态，外侧探测新连接。保留竞争者直到重新仲裁，Service 先删除时仍保持原端点隔离。
4. 每轮验空再复跑。结束后验空并销毁整个实验室。联调记录不包含密码、密钥、证书私钥、Secret 或来宾配置备份。

## M2.1 可重复环境

外层 Linux 容器使用 network none，仅加 NET_ADMIN 和 /dev/net/tun。先用 ip tuntap 创建 wan0，设 10.40.0.1/24 并启用，添加 10.50.0.0/24 via 10.40.0.2。无默认路由。QEMU TCG 使用独立磁盘、只读光盘和仅容器内可访问的串口，不记录登录过程。

- vtnet0 为受限用户网络，net=192.168.1.0/24，restrict=on，hostfwd=tcp:127.0.0.1:9443-192.168.1.1:443。
- vtnet1 接 wan0，MAC 52:54:00:00:77:01。控制台核对主机名 OPNsense.internal、版本、接口、WebGUI 证书 SHA-256 与外层握手证书一致。只在这张实验 WAN 配置静态 10.40.0.2/24，关闭该接口的私网和 bogon 拦截。禁止接入外部网络。
- 来宾确认无同名插件、库和规则，核对光盘包摘要。串口 sh 执行以下步骤。脚本在来宾建立独立 VNET 后端，直连 443 必须分别读到 A、B。退出由整台来宾销毁，不重复创建 jail。

```sh
set -e
export ENAT_DISPOSABLE_LAB=1
a=/usr/local/opnsense/scripts/external-nat/admin.php
pkg add /mnt/m2.pkg
pkg check -s os-external-nat
php "$a" initialize-new
php "$a" enable-anchors 0
configctl filter reload
php /usr/local/opnsense/scripts/external-nat/inspect.php
php "$a" inspect-anchors
sh /mnt/backend.sh
```

外层从 wan0 用 nc -vz -w 1 分别请求 10.40.0.2 的 8443、8444 和两个 VIP 的 443，检查路由正确且全部超时或被拒。检查 status 健康 Ready、零占用，mappings 覆盖完整、声明和风险为空。

## M2.2 只读接入

在新库 revision 1 上将 [wan.json](wan.json) 依次传入 admin.php preflight 和 commit 的标准输入。预检必须无受影响项，提交后 revision 2 且无风险。只启用一个入口，目标范围由实验控制器的两条 /32 和端口策略进一步限制。

默认自签 WebGUI 证书为 CA:FALSE，不能直接用作 Controller 的 CA。仅在本实验来宾内签发一次性 CA 与含 DNS SAN OPNsense.internal 的 WebGUI 证书，安装后重启 WebGUI。只导出公开 CA，在串口核对其摘要和新服务证书指纹。不要把私钥传出 VM。使用临时无管理权的 API 账户，权限仅为 External NAT Read 与 Write。通过不记录输出的隔离串口直接将认证对写入外层私有 tmpfs，移除来宾临时文件，销毁签发私钥。

本次验证预检、提交、证书链、主机名、版本、权限和静态组合成功。控制器只读确认前后设备保持 revision 2 且验空。

## M2.3 数据面核对

将 [pf-console](pf-console) 复制为外层容器的 /lab/pf-console 并保留执行权限。仅连接本轮来宾的 Unix 串口 /lab/console，控制台已由实验管理员进入 sh。将串口列数设为 1500，并保证运行期间独占串口。脚本只接受 rules 和 empty 两个参数，分别读取原生数字端口的专用规则对和调用本地 inspect-anchors。串口异常、未知输出或工具失败均停止。

联调通过 WAN 8443 到 A 的新连接，直接读取 vtnet1 的 rdr 和带标签 pass，目标为 10.50.0.10 的 443。8444 始终关闭。撤销后复测 8443 关闭，Anchor 空。两次分别在 revision 8 和 14 收尾。

## M2.4 与 M2.5 联合结果

2026-12-26 在同一台隔离来宾上由多个独立的测试控制面分轮验证。B 与 A 竞争同一入口时，新连接仍到 A。删除 A、核清后 B 自动接手。故障轮次在 B 生效后移除测试控制面内的 CA 配置，先删 Service，再删申请。此时 B 仍接收新连接，原 VIP 必须继续预留。恢复后先核清 B，再将入口交回 A。每轮最终检查两个端口关闭、专用 Anchor 与声明均空。

各轮版本、时间及证据限制见 [Controller 联验记录](../../../external-nat-controller/docs/m2.md)。来宾为真实 OPNsense 软件，使用虚拟网卡和隔离 VNET 手工预留后端，不覆盖物理设备、自动地址分配或协作保护。
