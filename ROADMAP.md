# External NAT 插件路线图

2027-01-02，[插件 1.0.2](docs/release.md#102-正式发布) 正式发布，改善查询与巡检争锁、脱敏诊断和回退交接异常下的撤销。沿用 Gateway API v1 和 SQLite v11。与 Controller 1.1.0 的[定向验收](docs/m5a.md#发布判断)有保留通过，已记录全局重载期间的短暂读取失败和 Controller 同步告警。

2026-12-31，[插件 1.0.1](https://github.com/c1emon/opnsense-external-nat/releases/tag/v1.0.1) 正式发布，支持独立 PF Anchor 共存。与 [Controller 1.1.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.1.0) 完成[定向补验](docs/m5a.md#101-草稿定向补验)。

2026-12-30，[External NAT Controller 1.0.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.0.0) 与 [OPNsense 插件 1.0.0](https://github.com/c1emon/opnsense-external-nat/releases/tag/v1.0.0) 正式发布。插件独立安装，使用 Gateway API v1-d2 和 SQLite v11。

[Gateway API v1](docs/api.md) 已定版，与上述 v1-d2 线上协议一致。两端独立发版，定版本身无需更换插件包或迁移 SQLite。新配对的测试范围以对应发行说明为准。

## 插件开发阶段

| 阶段 | 核心流程 | 说明 |
| --- | --- | --- |
| [P1 基础执行](docs/m1-validation.md) | 受限 HTTPS、接口读回、独立存储和静态 DNAT | 与 M1 一并记录 |
| [P2 本地授权](docs/p2-validation.md) | 预检声明，核对占用及额度，撤权后重算 | [授权规则](docs/requirements.md#p2-本地授权规则) |
| [P3 自主恢复](docs/p3-validation.md) | 断联期间修复已获授权的入口，证据不足时只核实或撤销 | [自主运行](docs/requirements.md#p3-自主运行规则) |
| [P4 本地保护](docs/p4-validation.md) | 异常停止、紧急停用、独立清理和显式恢复 | [保护规则](docs/requirements.md#p4-本地安全保护) |
| [P5、P6 双栈与动态跟随](docs/m4a-acceptance.md) | 逐入口授权和核实，换址后重新判断稳定性 | 与 M4A 一并记录 |
| [P7 原生管理界面](docs/p7.md) | 查看状态、配置本地策略、核实规则和维护设备 | 原生界面与联合路径限定通过 |
| [P8A 性能优化](docs/p8a.md) | 减少重复读写，保留加载前后的核验 | 完成代表性回归 |
| [P8B HTTPS 测量](docs/p8b-device.md) | 测量业务、并发、超时和恢复 | 实验压力档不代表生产容量 |
| [P8C 生命周期](docs/p8c.md) | 安装、备份、隔离恢复、同版换包、永久退役和卸载 | 未证明跨正式版本迁移 |

## 联合验收节点

| 阶段 | 验证范围 |
| --- | --- |
| [M1](docs/m1-validation.md) | 两端契约、权限和设备最小闭环 |
| [M2](tests/m2/README.md) | 静态 IPv4 TCP 经网关转发、撤销和再申请 |
| [M3](docs/m3-device.md) | 失联恢复、旧主保护和真实 LB 同址交接 |
| [M4A](docs/m4a-acceptance.md) | 单网关双栈、共享、动态跟随及故障隔离，限定通过 |
| [M5A](docs/m5a.md) | 配对制品、两种 Controller 部署与生命周期，1.0.0、1.0.1 与 1.0.2 分别按各自范围定向补验 |

## 正式发布与后续工作

已发布插件包和 SHA256 校验文件，详见[发布记录](docs/release.md)。实测平台为 OPNsense 26.7 CE Nano amd64。其他版本允许安装，实际可用功能仍取决于[平台与构建资格](docs/c7-compatibility.md)。

[多 Anchor 共存版](tests/README.md#多-anchor-共存定向复验)沿用系统 pfctl，升级前按[升级注意事项](docs/p8c.md)核对旧授权和第三方入口。后续独立版本计划使用官方 libpfctl，见 [PF 规则读取与迁移计划](docs/pf-read.md)。

[本地回归](tests/README.md)使用设备替身。真实 PF、原生权限、业务流量和退役交接需要另行授权的隔离环境。多网关、跨网关交接和进一步的 PF 深度优化后置。
