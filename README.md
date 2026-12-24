# External NAT for OPNsense

为 OPNsense 提供受管公网入口。插件负责本地授权、声明持久化、专用 PF Anchor 的规则管理和运行状态核对。调用方负责选择目标、决定新增与迁移，以及明确停止后的恢复。

项目处于初始化阶段，尚无可安装的插件。首版目标为 OPNsense 26.7 Community Edition，具体补丁版本以兼容性验证结果为准。

## 项目约定

| 项目 | 名称 |
| --- | --- |
| 插件源码目录 | `net/external-nat/` |
| 展示名称 | External NAT |
| `PLUGIN_NAME` | `external-nat` |
| 安装包 | `os-external-nat` |
| MVC 模块 | `Clemon/ExternalNat` |
| configd 服务标识 | `externalnat` |

## 开发起点

与 `external-nat-controller` 平级检出时，可从以下文档了解接入契约及已有实验。两个项目独立发布。

- `../external-nat-controller/docs/opnsense-plugin-draft.md` 记录插件侧需求草案。
- `../external-nat-controller/docs/opnsense.md` 定义 Controller 的正式接入契约。
- `../external-nat-controller/ROADMAP.md` 列出 M1 接口样例和隔离验证目标。
- `../external-nat-controller/docs/opnsense-firewall-hooks.md` 记录专用 Anchor 原型的实验结果和限制。
