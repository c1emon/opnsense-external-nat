#!/bin/bash
# Dedicated, detached lab-host only. No service or address on the Ethernet WAN.
set -euo pipefail
umask 077
root=/srv/lab/m4a5-wan
tools=$root/tools/usr
ns=en6wan
prefix=3ffe:6e61:7404::
[[ ${ENAT_DISPOSABLE_LAB:-} == 1 && $EUID == 0 && $# == 1 && -c /dev/ppp ]]
cd "$root"
[[ $PWD == "$(pwd -P)" && -e /run/netns/$ns ]]
ip -n "$ns" link show dev wan0 >/dev/null
links=$(ip -n "$ns" -o link show)
[[ -z $(awk -F'[: @]+' '$2 !~ /^(lo|wan0|ppp0)$/ {print $2}' <<<"$links") ]]
for fam in -4 -6; do
    routes=$(ip -n "$ns" "$fam" route show default)
    addresses=$(ip -n "$ns" "$fam" -o addr show dev wan0 scope global)
    [[ -z $routes && -z $addresses ]]
done
if [[ $1 == first ]]; then
    mkdir -m700 pppoe
fi
cd pppoe
[[ $PWD == "$(pwd -P)" && $(stat -c '%u:%a' .) == 0:700 ]]
exec 9>lock
flock -n 9
check_pid() {
    local pid=$1 name=$2
    [[ $pid =~ ^[1-9][0-9]*$ && $(cat "/proc/$pid/comm") == "$name" &&
       /proc/$pid/ns/net -ef /run/netns/$ns ]]
}
case "$1" in
    first|same|change)
        [[ ! -e ac.pid && ! -e dns.pid && ! -e $1 && $links != *ppp0:* ]]
        [[ ! -e /etc/ppp/options && ! -e /root/.ppprc ]]
        for app in pppd pppoe pppoe-server; do test -x "$tools/sbin/$app"; done
        n=2
        if [[ $1 == same ]]; then test -e first; fi
        if [[ $1 == change ]]; then test -e same; n=3; fi
        cat >options <<'EOF'
noauth
nobsdcomp
nodeflate
noccp
mtu 1492
mru 1492
+ipv6
ipv6 ::2,::1
EOF
        ip netns exec "$ns" env LD_LIBRARY_PATH="$tools/lib/x86_64-linux-gnu:$tools/lib" \
            "$tools/sbin/pppoe-server" -F -I wan0 -L 10.40.0.1 -R "10.40.0.$n" -N 1 \
            -q "$tools/sbin/pppd" -Q "$tools/sbin/pppoe" -O "$PWD/options" \
            9>&- </dev/null >"$1-ac.log" 2>&1 &
        echo $! >ac.pid
        sleep 1
        check_pid "$(<ac.pid)" pppoe-server
        touch "$1"
        echo "$1" >phase
        ;;
    link|ipv6)
        check_pid "$(<ac.pid)" pppoe-server
        phase=$(<phase)
        case "$phase" in first|same) n=2 ;; change) n=3 ;; *) exit 1 ;; esac
        ip -n "$ns" -4 -o addr show dev ppp0 | grep -F "10.40.0.1 peer 10.40.0.$n/" >/dev/null
        if [[ $1 == link ]]; then
            ip -n "$ns" -6 -o addr show dev ppp0 | grep -F 'fe80::2 peer fe80::1/128' >/dev/null
            # Keep the local link address without exposing the peer as a bind address.
            ip -n "$ns" -6 addr del fe80::2 peer fe80::1/128 dev ppp0
            ip -n "$ns" -6 addr add fe80::2/64 dev ppp0 nodad
            ip -n "$ns" -6 addr add "${prefix}1/64" dev ppp0 nodad
            if [[ $phase == change ]]; then
                ip -n "$ns" route add 10.40.0.2/32 dev ppp0
                ip -n "$ns" -6 route add "${prefix}2/128" dev ppp0
            fi
            for i in 2 "$n"; do
                ip -n "$ns" route get "10.40.0.$i" from 10.40.0.1 | grep -w ppp0
                ip -n "$ns" -6 route get "$prefix$i" from "${prefix}1" | grep -w ppp0
                [[ $n == 3 ]] || break
            done
            exit 0
        fi
        test ! -e dns.pid
        ip -n "$ns" -6 -o addr show dev ppp0 | grep -F "${prefix}1/64" >/dev/null
        ip netns exec "$ns" dnsmasq --no-daemon --conf-file=/dev/null --port=0 \
            --interface=ppp0 --except-interface=lo --bind-interfaces --enable-ra \
            --dhcp-range="$prefix$n,$prefix$n,64,10m" --dhcp-leasefile="$PWD/$phase.leases" \
            9>&- </dev/null >"$phase-dns.log" 2>&1 &
        echo $! >dns.pid
        sleep 1
        check_pid "$(<dns.pid)" dnsmasq
        ip netns exec "$ns" ss -uln | grep -E ':547[[:space:]]' >/dev/null
        ;;
    down)
        for pair in dns:dnsmasq ac:pppoe-server; do
            file=${pair%:*}.pid
            if [[ ! -f $file ]]; then
                [[ $file == dns.pid ]]
                continue
            fi
            pid=$(<"$file")
            check_pid "$pid" "${pair#*:}"
            kill -TERM "$pid"
            for _ in {1..100}; do
                [[ -e /proc/$pid ]] || break
                sleep .1
            done
            test ! -e "/proc/$pid"
            rm "$file"
        done
        for _ in {1..30}; do
            links=$(ip -n "$ns" -o link show)
            [[ $links == *ppp0:* ]] || exit 0
            sleep 1
        done
        echo 'ppp0 still present' >&2
        exit 1
        ;;
    *) exit 2 ;;
esac
