#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."
docker run --rm --pull=never --network none --read-only --tmpfs /tmp:rw,nosuid,nodev --cap-drop ALL --security-opt no-new-privileges \
    -v "$PWD/net:/work/net:ro" -v "$PWD/tests:/work/tests:ro" -w /work \
    php@sha256:b81219eb5ea552160b50778b391694647dd49b75436365358052e1cbb01359a6 \
    sh -ec 'php -l tests/p8b/device.php && php tests/p8b/local.php && php tests/p8b/backup.php'
