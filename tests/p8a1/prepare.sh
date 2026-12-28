#!/bin/sh
# Generate the trace overlay in a private staging directory, outside the checkout.
set -eu
test "$#" = 1
out=$(cd "$1" && pwd -P)
cd "$(dirname "$0")/../.."
case "$out" in "$PWD"|"$PWD"/*|/|/usr/local/opnsense|/usr/local/opnsense/*) exit 2;; esac
test ! -e "$out/trace"
archive=$(mktemp)
trap 'rm -f "$archive"' EXIT
docker run --rm --pull=never --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
    -v "$PWD/net:/work/net:ro" -v "$PWD/tests:/work/tests:ro" \
    --tmpfs /stage:rw,nosuid,nodev -w /work \
    php@sha256:b81219eb5ea552160b50778b391694647dd49b75436365358052e1cbb01359a6 sh -ec 'php tests/p8a1/prepare.php >&2 && tar -C /stage -cf - trace' > "$archive"
tar -C "$out" -xf "$archive"
