#!/bin/sh
# Run from the isolated Nano guest console after installing the preview.
set -eu
test "${ENAT_DISPOSABLE_LAB:-}" = 1
test "$(id -u)" = 0
test "$(uname -s)" = FreeBSD
case "${1:-}" in
    ready|unavailable) ;;
    *) exit 2 ;;
esac

snapshot='configctl external-nat snapshot'
denied=$(su -m nobody -c "$snapshot" 2>&1 || true)
test "$denied" = 'Action not allowed or missing'
echo "Unrelated local account: denied"

root_result=$(configctl external-nat snapshot)
web_result=$(su -m wwwonly -c "$snapshot")
test "$root_result" = "$web_result"
if [ "$1" = ready ]; then
    # shellcheck disable=SC2016
    printf '%s' "$root_result" | php -r '
        $s = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
        exit(is_string($s["revision"] ?? null) && is_bool($s["registerAnchors"] ?? null)
            && is_int($s["capacity"] ?? null) && !isset($s["error"]) ? 0 : 1);'
    echo "Root and Web service: matching snapshot"
    exit 0
fi

failure='{"error":"EvidenceIncomplete"}'
test "$root_result" = "$failure"
count_output_files() {
    find /tmp -maxdepth 1 -type f -name 'tmpcfd_*' | wc -l | tr -d ' '
}
before=$(count_output_files)
for _ in 1 2 3 4 5; do
    test "$(configctl external-nat snapshot)" = "$failure"
done
after=$(count_output_files)
echo "Five handled failures, tmpcfd files before=$before after=$after"
test "$after" -le "$before"
