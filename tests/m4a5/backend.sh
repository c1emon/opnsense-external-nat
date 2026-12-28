#!/bin/sh
# Reuse the fixed dual-stack jail, its four listeners and /tmp/m4a3.receipts.
set -eu
test "$(pkg query %v os-external-nat)" = 0.10.0
test "$(grep -c ' = 0\.9\.0$' tests/m4a3/backend.sh)" = 1
sed 's/ = 0\.9\.0$/ = 0.10.0/' tests/m4a3/backend.sh | sh -e
test "$(jexec m4back sockstat -46 -wl -p 56301 | grep -c ':56301')" = 4
