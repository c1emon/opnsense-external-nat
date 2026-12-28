# 本地回归

在仓库根目录运行。使用一次性无网络 root 容器，PHP 8.3 CLI 含 SQLite3 和 SimpleXML。宿主仅只读提供插件、测试和同级 Controller 的 v1-d2 样例。临时库和锁在容器内。

```sh
docker run --rm --network none --read-only --tmpfs /tmp:rw,nosuid,nodev \
  --cap-drop ALL --security-opt no-new-privileges \
  -v "$PWD/net:/work/net:ro" -v "$PWD/tests:/work/tests:ro" \
  -v "$(cd ../external-nat-controller/contracts/gateway/v1/examples && pwd -P):/examples:ro" \
  -e ENAT_EXAMPLES=/examples -w /work php:8.3-cli-alpine sh tests/run-local.sh
```

[运行脚本](run-local.sh)先检查 PHP 语法，逐进程执行 P2 到 P4 的本地用例和短写变体，再执行 local 下按行为命名的测试。support 存放共用断言、样例加载和模拟设备。新增本地用例放在 local，辅助文件放在 support。来宾脚本保留阶段路径，仅按各自的隔离复验说明运行。

本地回归使用真实临时 SQLite 数据库和设备替身。原生 PF、开机、ACL 与 HTTPS 需要[隔离来宾](p4/README.md)。

## M4A.1 本地范围

[同号回归](local/udp-loop.php)使用共用 56301 样例验证 TCP 单独授权、双协议共存、同协议竞争、丢弃删除回包后重读 SQLite、反向撤销和验空。[策略测试](local/udp-policy.php)覆盖管理员规则与本地授权。[观察测试](local/udp-observation.php)覆盖异协议偏差、失效后的核清和旧事件兼容。[M4A.1 来宾复验](../docs/m4a1-device.md)将实际 PF 文本、新流收发与本地模拟结果分开记录。

## 历史版本

历史实验使用对应版本的源码和测试。复验 0.6.6 时可直接使用 `9eadd6f`，其中 lab45 固定核对 0.6.6 和 Full。若使用当前测试目录，需将 support 一并带入隔离来宾。当前 lab45 默认复验 0.6.6。按 [P4.5 说明](p4/README.md#p45)复验 0.6.7 时，候选包使用 `--candidate=0.6.7`，最终包使用 `--full=0.6.7`。测试辅助代码保留旧包加载方式，插件入口只使用当前加载器。P2.1 的独立来宾脚本仍配合 0.4.0 使用，步骤在 [P2.1 验证记录](../docs/p21-validation.md)。
