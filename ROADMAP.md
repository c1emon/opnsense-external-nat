# External NAT 插件路线图

首版目标为 **1.0.0**，配对 [External NAT Controller](https://github.com/c1emon/external-nat-controller)。插件独立安装，使用 Gateway API v1-d2 和 SQLite v11。两仓 1.0.0 发布草稿已在隔离环境完成定向补验，结论限定于实测范围，未正式发布。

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
| [M5A](docs/m5a.md) | 配对候选包、两种 Controller 部署与生命周期，1.0.0 草稿定向补验限定通过 |

## 发布前

按[平台与构建资格](docs/c7-compatibility.md)核对设备条件和测试范围，按[发布手册](docs/release.md)在兼容 FreeBSD 环境生成插件包和校验信息。使用与 Controller 配对的最终制品复验改动路径，核对版本、已知限制和恢复步骤，经人工批准后发布。

[本地回归](tests/README.md)使用设备替身。真实 PF、原生权限、业务流量和退役交接需要另行授权的隔离环境。多网关、跨网关交接和进一步的 PF 深度优化后置。
