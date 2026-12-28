#!/bin/sh
# Disposable offline PHP container only. Never discover tests in guest directories.
set -eu
cd "$(dirname "$0")/.."
if [ -n "${ENAT_DISPOSABLE_LAB:-}" ] || [ -d /usr/local/opnsense ]; then
    echo 'Local regression only. Refusing guest environment.' >&2
    exit 2
fi
: "${ENAT_EXAMPLES:=../external-nat-controller/contracts/gateway/v1/examples}"
export ENAT_EXAMPLES
for scenario in create-delete discovery dynamic-follow dynamic-ipv4-ambiguity; do
    test -r "$ENAT_EXAMPLES/$scenario.json" || { echo "Missing example: $scenario" >&2; exit 2; }
done
php -r 'exit(class_exists("SQLite3") && class_exists("SimpleXMLElement") ? 0 : 1);'

for f in $(find net/external-nat/src tests -type f \( -name '*.php' -o -name '*.inc' -o -name '*-external-nat' \)); do
    php -l "$f" >/dev/null
done
echo "PHP syntax OK"
count=0
run() {
    printf '%s\n' "Running $*"
    php "$@"
    count=$((count + 1))
}
# Historical regression cases kept at their documented paths.
for f in p21/policy p2/unit-api p2/unit-check p2/unit22 p2/unit23 p2/unit24 p2/unit25 p2/unit26 \
    p3/confirmation p3/containment p3/contracts p3/incident p3/inspection p3/interleaving \
    p3/journal p3/readback p3/recover p3/repair p3/retry p3/review-anchor p3/review p3/rollback \
    p4/unit41 p4/unit42 p4/unit43 p4/unit44 p4/unit45 p4/unit46; do
    run "tests/$f.php"
done
run tests/p4/unit46.php --partial
for f in tests/local/*.php; do
    run "$f"
done
echo "Passed $count local test runs"
