# External NAT for OPNsense

为 OPNsense 提供受管公网入口。插件负责本地授权、声明持久化、专用 PF Anchor 的规则管理和运行状态核对。调用方负责选择目标、决定新增与迁移，以及明确停止后的恢复。

插件侧首版需求和 API v1 基线为 `d728f9d`，开发前设计基线为 `756e30d`。M1.2 已在隔离的 OPNsense 26.7 CE Nano amd64 上复验 0.1.4 实验包。根据配置并发与自动回退实验，插件权威业务状态统一使用本地 SQLite，日常只读 `config.xml`。正常重启保留有限自主恢复的设计，历史数据库和整机快照须由管理员先隔离再恢复。详见[实验记录](docs/m12-validation.md)和[复验步骤](tests/m12/README.md)。

实验包的 HTTPS 接口只提供管理员 Settings 查看、capabilities 和 status。首次建库和选择挂载仅限本地管理员通过控制台显式执行。默认不挂载 Anchor，不声明完整 v1 或仅清理兼容性，不支持映射写入。尚未发布或验证其他补丁版本。

## 首版文档

- [正式需求](docs/requirements.md)规定授权、入口生命周期、本地保护及 M1 验收边界。
- [API v1 接入契约](docs/api.md)定义设备读写、版本、错误、运行证据和恢复语义。具体传输格式待两端联调确认。
- [共用 JSON 样例](contracts/v1/examples/README.md)包含 M1 三条基本路径，以及独立修复、地址失效交接、异常恢复、兼容和退避场景。
- [技术设计](docs/design.md)说明原生插件集成、写入协调、PF 核对和异常恢复。
- [开发路线图](ROADMAP.md)列出各阶段交付条件、隔离 VM 拓扑和验证顺序。

## 项目约定

| 项目 | 名称 |
| --- | --- |
| 插件源码目录 | `net/external-nat/` |
| 展示名称 | External NAT |
| `PLUGIN_NAME` | `external-nat` |
| 安装包 | `os-external-nat` |
| MVC 模块 | `Clemon/ExternalNat` |
| configd 服务标识 | `externalnat` |

## Controller 基线与研究记录

与 `external-nat-controller` 平级检出时，可从以下文档了解接入契约及已有实验。两个项目独立发布。

- `../external-nat-controller/docs/opnsense-plugin-draft.md` 保留早期插件草案，当前插件需求见本仓库正式需求。
- `../external-nat-controller/docs/opnsense.md` 定义 Controller 的正式接入契约。
- `../external-nat-controller/ROADMAP.md` 列出 M1 接口样例和隔离验证目标。
- `../external-nat-controller/docs/opnsense-firewall-hooks.md` 记录专用 Anchor 原型的实验结果和限制。
