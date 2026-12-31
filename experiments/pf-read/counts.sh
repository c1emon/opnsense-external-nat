#!/bin/sh
# Count a single double read for each method on the current disposable fixture.
set -eu
test "${ENAT_DISPOSABLE_LAB:-}" = 1
test "$#" = 1
case "$1" in 0|10|100|500) ;; *) exit 2 ;; esac
cd "$(dirname "$0")"
umask 077
work=$(mktemp -d /tmp/enat-count.XXXXXXXX)
trap 'rm -f "$work/trace" "$work/events" "$work/count"; rmdir "$work"' EXIT
for method in A B C D E; do
    case "$method" in
        A) name=pfctl; processes=12 ;;
        B|C) name=pfread; processes=1 ;;
        D|E) name=cached; processes=1 ;;
    esac
    # System call metadata only, including the real benchmark's child processes.
    ktrace -i -t c -f "$work/trace" php -d memory_limit=256M bench.php count "$1" "$method" >/dev/null
    kdump -f "$work/trace" > "$work/events"
    sends=$(awk -v name="$name" -v expected="$processes" '
        /Events dropped\./ { bad++ }
        $2 == name && $3 == "RET" && $4 == "sendto" {
            if ($5 + 0 <= 0) bad++
            n++
            p[$1]++
        }
        END {
            for (i in p) k++
            if (bad || k != expected || n == 0) exit 1
            print n
        }' "$work/events")
    rm "$work/trace" "$work/events"
    # Replay the same commands with message classification in a separate run.
    php count.php "$method" > "$work/count"
    jq -ce --argjson n "$1" --argjson calls "$sends" '
        select(.calls == $calls and .messages == (.by_cmd | add)) |
        {mappings: $n, sendto: $calls} + .' "$work/count"
done
