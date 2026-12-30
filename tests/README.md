# 测试入口

## 本地回归

在仓库根目录运行。使用一次性无网络 root 容器，PHP 8.3 CLI 含 SQLite3 和 SimpleXML。宿主仅只读提供插件、测试和同级 Controller 的 [Gateway API v1 样例](../docs/api.md)。临时库和锁在容器内。

```sh
docker run --rm --pull=never --network none --read-only --tmpfs /tmp:rw,nosuid,nodev \
  --cap-drop ALL --security-opt no-new-privileges \
  -v "$PWD/net:/work/net:ro" -v "$PWD/tests:/work/tests:ro" \
  -v "$(cd ../external-nat-controller/contracts/gateway/v1/examples && pwd -P):/examples:ro" \
  -e ENAT_EXAMPLES=/examples -w /work php:8.3-cli-alpine sh tests/run-local.sh
```

[运行脚本](run-local.sh)检查 PHP 语法，逐进程执行 P2–P4 用例、短写变体和 [local](local/) 下的回归。[support](support/) 提供共用断言和设备替身。测试使用真实临时 SQLite，原生 PF、开机、ACL、HTTPS 和系统重载须在另行授权的隔离来宾验证。

| 专项 | 运行方式 |
| --- | --- |
| 跨仓 | 从 [Controller](../../external-nat-controller/docs/m4a-acceptance.md) 运行跨仓用例。[标准输入输出桥接](support/dual-wire.php)仅接受预设测试事件，模拟接口、时间与 PF |
| 管理页面 | 在 `tests/web` 运行 `pnpm install --frozen-lockfile --ignore-scripts` 和 `pnpm test`。用 `CHROME_BIN` 指定已有 Chromium 或 Chrome。请求使用本地响应，不覆盖原生 Volt 和会话 |
| 性能 | [离线采样](p8a1/README.md)单独运行，普通回归不设墙钟耗时门槛 |
| 生命周期 | 另执行 `sh tests/p8c/run.sh`，通过禁网容器检查安装路径。禁止在设备上直接运行内部脚本 console.sh |

## PPPoE 离线复验

[C 夹具](local/pppoe-probe.c)仅使用合成的 netgraph 回包。使用匹配的头文件编译，不访问内核接口。

```sh
cc -Wall -Wextra -Werror -O2 tests/local/pppoe-probe.c net/external-nat/contrib/pppoe.c -o /tmp/enat-pppoe-test
/tmp/enat-pppoe-test
```

## 隔离来宾

仅使用对应版本的源码、脚本和样例，在可销毁、无外联环境运行。核实包摘要、设备身份、初始空态和网络隔离，再执行场景。检查声明、未决、规则和流量后清理临时资源。旧实验脚本可能注入故障或更改配置，禁止用于现有网关。

- 安装、接口和最小写入见 [M1.2](m12/README.md)、[M1.3](m13/README.md)、[M1.4](m14/README.md)。
- 静态策略、巡检与恢复见 [P2](p2/README.md)、[P3](p3/README.md)、[P4](p4/README.md)。[M2](m2/README.md) 使用 0.6.7 最终包，[M3](m3/README.md) 复验失联和重启。
- [M4A](../docs/m4a-acceptance.md) 覆盖双栈、多入口和动态跟随。按场景选用[固定后端](m4a5/README.md)、[PPPoE](m4a5/pppoe/README.md)或[综合联测](m4a6/README.md)。
- 设备性能、容量和生命周期见 [P8A](p8a1/device.md)、[P8B](p8b/README.md)、[P8C](../docs/p8c.md)。
