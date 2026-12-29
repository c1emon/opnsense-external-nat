#!/bin/sh
# Exercise the installed CLI paths in a disposable container, with no host database or PF access.
set -eu
cd "$(dirname "$0")/../.."
docker run --rm --pull=never --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
    --tmpfs /usr/local/var:rw,nosuid,nodev --tmpfs /run:rw,nosuid,nodev --tmpfs /tmp:rw,nosuid,nodev \
    -v "$PWD/net/external-nat/src/opnsense:/usr/local/opnsense:ro" \
    -v "$PWD/tests/p8c:/work:ro" php:8.3-cli-alpine sh /work/console.sh
