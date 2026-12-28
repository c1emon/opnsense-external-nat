#!/bin/sh
set -eu
sh tests/m4a5/backend.sh
# A second TCP target lets the two Static contenders share a target distinct from the Dynamic owner.
test ! -e /tmp/m4a6-echo.php
umask 077
set -C
: > /tmp/m4a6.56302.receipts
awk '
    { sub(/:56301/, ":56302") }
    /if \(!file_put_contents/ {
        extra = $0
        sub("m4a3.receipts", "m4a6.56302.receipts", extra)
        print extra " exit(1); }"
    }
    { print }
' tests/m4a3/echo.php > /tmp/m4a6-echo.php
grep -Fq 'm4a6.56302.receipts' /tmp/m4a6-echo.php
daemon -f /usr/sbin/jexec m4back /usr/local/bin/php /tmp/m4a6-echo.php tcp4
sleep 1
test "$(jexec m4back sockstat -4 -wl -p 56302 | grep -c '10.92.0.40:56302')" = 1
echo 'second TCP4 listener ready'
