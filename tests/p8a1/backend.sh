#!/bin/sh
set -eu
sh tests/m4a6/backend.sh
umask 077
set -C
: > /tmp/p8a1.receipts
daemon -f /usr/sbin/jexec m4back /usr/local/bin/php "$PWD/tests/p8a1/echo.php"
sleep 1
test "$(jexec m4back sockstat -4 -wl | grep -Ec '10\.92\.0\.40:300([0-4][0-9]|5[0-7]) ')" = 58
echo '58 independent TCP4 targets ready'
