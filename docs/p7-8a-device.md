# P7.8A 原生 Web GUI 隔离验收

2026-12-29 · [设计](p7-1.md) · [本地回归](p7-local.md) · [路线图](../ROADMAP.md#p7-管理界面)

**限定通过。** 在一台隔离 KVM 网关上用两轮全新系统盘验证安装与界面。保持仓库默认 Unsupported 和空发布能力，未接 Controller，未创建受管映射。P7.8B 承接有业务映射时的页面、规则与恢复一致性。

## 环境与复验

沿用 [M4A.4 介质摘要和 plugins 版本](m4a4-device.md#介质和资格边界)。OPNsense 26.7 CE Nano amd64，4 vCPU、4 GiB、8 GiB 系统盘，受限 LAN 与 WAN，管理只经回环转发。浏览器登录前比对串口和 HTTPS 证书指纹，并限定信任来宾公钥。使用 Chromium 原生登录、真实用户权限和页面脚本。未保存会话和登录材料到仓库。

将官方 Mk、Templates、插件目录（含两个 +POST 脚本，排除 work）经只读介质传入空白来宾。核对摘要后执行 make check、make package、pkg add 和 pkg check -s，核对安装的 VerifiedBuild.php 与源码一致。本轮最终 os-external-nat 0.10.0 包 SHA-256 为 `6eaa3122e1718adbc3c466059695ab0a3ac1dc3fd85e7f448018aa97f45da8f2`。仅标识本次构建，临时包未发布。

## 首轮发现与最终复验

1. 全新系统不存在专用 Anchor，FreeBSD 拒绝按名称读取子规则。原检查返回 Unknown，页面不能加载。修正后，仅在已注册、无声明、无孤儿、无保护且名称可用时，核对 PF 启用及两轮稳定的主规则和名称列表。明确缺失才返回 Mismatch。普通数据面读取不变。
2. 新装包未立即生成定时任务。安装和卸载脚本调用原生 pluginctl 刷新 cron。实际验证安装后 root 计划中只有一条每分钟 tick，07:53、07:54 UTC 连续两次自动巡检成功，工作时间戳推进。未执行卸载测试。
3. 从 Services 菜单进入 Status。空库前状态请求返回 503，维护入口可用。显式初始化得到 revision 0、未注册，注册得到 1、Mismatch。独立确认一次全局加载，收到回执后核实先返回 503，页面只重试核实，随后返回 Verified 并禁用加载。串口确认 rdr 和 filter 两处调用点，inspect-anchors 验空通过。
4. Web 预检并提交一条隔离 IPv4 TCP 策略，双额度 4/8、稳定期 90 秒。页面重读与 CLI 导出一致，revision 2。Mappings 空列表与手动 PF 核实成功。紧急停用发布标记并持久化到 revision 3，解除到 4，最终用量为 0/0，无待撤销、事件或孤儿。
5. 修正原生主题下退役标题前景与背景同色、Settings 文本输入宽度和网格溢出。首次安装及挂载移至维护操作前。复核桌面视口和 390 像素窄屏，Settings 无横向溢出。

## 代表性账号

| 原生授权 | 浏览器结果 |
| --- | --- |
| Management View | 仅 Status、Mappings。能手动核实，直接打开 Settings 和 Maintenance 返回 404。不能紧急停用 |
| View + Emergency Disable | 可停用，无设置及维护标签，维护核实请求被拒 |
| View + Management Settings + Management Maintenance | 可配置、维护与解除，无停用按钮，停用请求被拒 |

三者均未获 Gateway 权限，访问 v1/status 均被拦截。无权 API 在原生浏览器会话中返回 302 至允许页面，跟随后为 HTML，不能将最终 200 当作 API 成功。越权停用检查后状态仍未停用。未覆盖所有权限组合或机器凭据认证。

## 边界与收尾

普通状态读取与巡检争锁时观察到短暂 503，页面显示未确认，手动刷新恢复。空库停用只验证保护开关，无法证明有流量时规则撤销及新流阻断。未验证生产资格、备份、升级、卸载、容量或跨网关操作。

两轮临时来宾均关机，已清除实验宿主的磁盘、介质与辅助程序，关闭管理转发。常驻 K3s Ready、LB 1/1、保留 Claim 为 Confirmed Protected、一个监听和原回显，双族转发保持关闭。后续实机测试另行授权。
