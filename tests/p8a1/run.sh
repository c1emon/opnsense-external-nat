#!/bin/sh
# Run inside the disposable offline PHP container described in tests/README.md.
set -eu
cd "$(dirname "$0")/../.."
if [ ! -f /.dockerenv ] || [ -d /usr/local/opnsense ] || [ "${ENAT_DISPOSABLE_LAB+x}" ]; then
    echo 'Offline Docker simulation only' >&2
    exit 2
fi
: "${ENAT_EXAMPLES:?Mount the Controller examples read-only}"
case "${1-}" in plain|trace) mode=$1; shift;; *) echo 'Expected plain or trace' >&2; exit 2;; esac
# Only the private copy is instrumented. Separate processes avoid reusing PHP statics.
tmp=$(mktemp -d /tmp/p8a1.XXXXXXXX)
trap 'rm -rf "$tmp"' EXIT
lib=net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat
mkdir -p "$tmp/$lib" "$tmp/tests/p8a1" "$tmp/tests/support"
cp "$lib"/*.php "$tmp/$lib/"
cp tests/support/common.php tests/support/simulation.php tests/support/sharing.php "$tmp/tests/support/"
cp tests/p8a1/*.php "$tmp/tests/p8a1/"
cd "$tmp"
export TMPDIR="$tmp"
if [ "$mode" = trace ]; then
    php tests/p8a1/instrument.php
fi
P8A1_MODE=$mode php tests/p8a1/profile.php "$@"
