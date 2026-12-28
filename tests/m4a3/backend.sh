#!/bin/sh
set -eu
test "${ENAT_DISPOSABLE_LAB:-}" = 1
test "$(hostname)" = OPNsense.internal
test "$(pkg query %v os-external-nat)" = 0.9.0
ifconfig vtnet1 | grep -q 'ether 52:54:00:00:77:01'
ifconfig vtnet1 | grep -q 'inet 10.40.0.2 '
test "$(sysctl -n net.inet.ip.forwarding)" = 1
test "$(sysctl -n net.inet6.ip6.forwarding)" = 1
ifconfig vtnet1 | grep -q 'inet6 fd40::2 '
test ! -e /tmp/m4a3.receipts
if ifconfig epair0a >/dev/null 2>&1 || jls -j m4back >/dev/null 2>&1; then
    exit 1
fi
umask 077
touch /tmp/m4a3.receipts
jail -c name=m4back persist vnet
ifconfig epair0 create
ifconfig epair0b vnet m4back
ifconfig epair0a inet 10.92.0.1/24 up
ifconfig epair0a inet6 -ifdisabled
ifconfig epair0a inet6 3ffe:6e61:7403::1/64 alias
jexec m4back ifconfig epair0b inet 10.92.0.40/24 up
jexec m4back ifconfig epair0b inet6 -ifdisabled
jexec m4back ifconfig epair0b inet6 3ffe:6e61:7403::40/64 alias
sleep 3
jexec m4back route add -net 10.40.0.0/24 10.92.0.1
jexec m4back route add -inet6 -net fd40::/64 3ffe:6e61:7403::1
for protocol in tcp4 udp4 tcp6 udp6; do
    daemon -f /usr/sbin/jexec m4back /usr/local/bin/php "$PWD/tests/m4a3/echo.php" "$protocol"
done
sleep 1
test "$(jexec m4back sockstat -46 -wl -p 56301 | grep -c ':56301')" = 4
echo "four fixed listeners ready"
