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
