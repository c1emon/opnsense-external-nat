#!/bin/sh
set -eu
test "${ENAT_DISPOSABLE_LAB:-}" = 1
test "$(hostname)" = OPNsense.internal
test "$(pkg query %v os-external-nat)" = 0.7.0
ifconfig vtnet1 | grep -q 'ether 52:54:00:00:77:01'
ifconfig vtnet1 | grep -q 'inet 10.40.0.2 '
test "$(sysctl -n net.inet.ip.forwarding)" = 1
test ! -e /tmp/m4a1.receipts
if ifconfig epair0a >/dev/null 2>&1 || jls -j m4back >/dev/null 2>&1; then
    exit 1
fi
umask 077
touch /tmp/m4a1.receipts
jail -c name=m4back persist vnet
ifconfig epair0 create
ifconfig epair0b vnet m4back
ifconfig epair0a inet 10.50.0.1/24 up
jexec m4back ifconfig epair0b inet 10.50.0.10/24 up
jexec m4back route add -net 10.40.0.0/24 10.50.0.1
for protocol in tcp udp; do
    daemon -f /usr/sbin/jexec m4back /usr/local/bin/php "$PWD/tests/m4a1/echo.php" "$protocol"
done
sleep 1
jexec m4back sockstat -4 -l | grep '10.50.0.10:56301'
