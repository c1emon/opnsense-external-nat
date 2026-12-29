#!/bin/sh
# Verify downloaded release assets without interpreting the manifest as paths.
set -eu
export LC_ALL=C
fail() { echo "$*" >&2; exit 1; }

case $# in 2|3) ;; *) fail 'Usage: verify-dist.sh VERSION DIR [MANIFEST_SHA256]' ;; esac
case "$1" in ''|*[!0-9.]*) fail 'Expected stable X.Y.Z' ;; esac
printf '%s\n' "$1" | grep -Eq '^[1-9][0-9]*\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$' ||
    fail 'Only stable versions from 1.0.0 are supported'
pkg="os-external-nat-$1.pkg"
[ -d "$2" ] && [ ! -L "$2" ] || fail 'Expected a directory'
case "$2" in /*) dir=$2 ;; *) dir=./$2 ;; esac
cd "$dir" || fail 'Cannot enter distribution directory'

for file in "$pkg" SHA256SUMS; do
    [ -f "$file" ] && [ ! -L "$file" ] && [ -s "$file" ] || fail "Invalid file: $file"
done
extra=$(find . ! -name . -prune ! -name "$pkg" ! -name SHA256SUMS -print)
[ -z "$extra" ] || fail 'Unexpected distribution entry'

checksum=$(sha256sum "$pkg")
printf '%s\n' "$checksum" | cmp -s - SHA256SUMS || fail 'Package checksum or manifest format mismatch'
manifest=$(sha256sum SHA256SUMS)
digest=${manifest%% *}
[ "$#" -eq 2 ] || [ "$3" = "$digest" ] || fail 'Manifest checksum mismatch'
printf '%s\n' "$digest"
