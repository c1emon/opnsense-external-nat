#!/bin/sh
# Only in a new disposable Nano guest, after checking the console and WAN.
set -eu
test "${ENAT_DISPOSABLE_LAB:-}" = 1 && test "$(hostname)" = OPNsense.internal || exit 1
ifconfig vtnet1 | grep -q 'ether 52:54:00:00:77:01'
ifconfig vtnet1 | grep -q 'inet 10.40.0.2 '
test "$(sysctl -n net.inet.ip.forwarding)" = 1
if ifconfig epair0a >/dev/null 2>&1 || jls -j m2back >/dev/null 2>&1; then
    exit 1
fi
jail -c name=m2back persist vnet
ifconfig epair0 create
ifconfig epair0b vnet m2back
ifconfig epair0a inet 10.50.0.1/24 up
jexec m2back ifconfig epair0b inet 10.50.0.10/24 up
jexec m2back ifconfig epair0b inet 10.50.0.11/32 alias
jexec m2back route add -net 10.40.0.0/24 10.50.0.1
for pair in 10:A 11:B; do
    ip="10.50.0.${pair%:*}"
    daemon -f /usr/sbin/jexec m2back /usr/local/bin/php -r '
        $socket = stream_socket_server("tcp://".$argv[1].":443");
        if (!$socket) exit(1);
        while ($client = stream_socket_accept($socket, -1)) {
            fwrite($client, $argv[2]."\n");
            fclose($client);
        }
    ' "$ip" "${pair#*:}"
done
sleep 2
test "$(nc -w 3 10.50.0.10 443 </dev/null)" = A
test "$(nc -w 3 10.50.0.11 443 </dev/null)" = B
echo "A, B reachable from gateway"
