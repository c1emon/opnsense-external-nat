#!/bin/sh
# After reboot and IPCP. Reuse the guest's fixed VNET and receipt format.
set -eu
src=tests/m4a3/backend.sh
test "$(grep -c ' = 0\.9\.0$' "$src")" = 1
test "$(grep -c '^ifconfig vtnet1 | grep -q .inet 10\.40\.0\.2 ' "$src")" = 1
test "$(grep -c '^ifconfig vtnet1 | grep -q .inet6 fd40::2 ' "$src")" = 1
test "$(grep -c 'route add -inet6 -net fd40::/64' "$src")" = 1
script=$(sed -e 's/ = 0\.9\.0$/ = 0.10.0/' \
    -e '/^ifconfig vtnet1 | grep -q .inet 10\.40\.0\.2 /s/vtnet1/pppoe0/' \
    -e '/^ifconfig vtnet1 | grep -q .inet6 fd40::2 /d' \
    -e 's@-net fd40::/64@-net 3ffe:6e61:7404::/64@' "$src")
printf '%s\n' "$script" | sh -e
test "$(jexec m4back sockstat -46 -wl -p 56301 | grep -c ':56301')" = 4
