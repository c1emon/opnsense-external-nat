# P3 隔离验证

沿用 [P2 隔离环境](../p2/README.md)，只在一次性来宾或无网络 root 测试容器执行。ENAT_EXAMPLES 指向只读 Controller 同版样例目录。

```sh
set -e
for t in tests/p21/policy.php tests/p2/unit*.php tests/p3/{confirmation,incident,journal,readback,recover,rollback}.php; do
    php "$t"
done
```

上述循环使用支持花括号展开的 shell。journal 需要能启动和终止本测试创建的 PHP 子进程。readback 只在测试进程的命名空间模拟已提交后的文件权限读取失败。

按 P2 方式安装当前实验包，必须使用全新的实验库。在空 Anchor 挂载后给 vtnet1 添加 10.40.0.2/24 和 10.40.0.3/32，设置 ENAT_DISPOSABLE_LAB=1。运行 php tests/p3/lab31.php 将在隔离来宾真实写入 9443 错误端口并产生不可自动解除的严重事件。务必最后运行，验空后销毁实验实例，不要复用该库。启动热日志和原生配置回退实验边界见[实验记录](../../docs/p31-validation.md)。
