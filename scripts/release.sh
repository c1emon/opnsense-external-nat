#!/bin/sh
# Run from a clean plugin source root. Never modify VerifiedBuild.
set -eu
fail() { echo "$*" >&2; exit 1; }

mode=${1:-}
version=${2:-}
case "$version" in ''|*[!0-9.]*) fail 'Expected stable X.Y.Z' ;; esac
printf '%s\n' "$version" | grep -Eq '^[1-9][0-9]*\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$' ||
    fail 'Only stable versions from 1.0.0 are supported'
plugin=net/external-nat
gate=opnsense/mvc/app/library/Clemon/ExternalNat/VerifiedBuild.php
expected="os-external-nat-$version.pkg"

check_source() {
    test "$(awk '$1=="PLUGIN_VERSION=" && NF==2 {print $2}' "$plugin/Makefile")" = "$version" ||
        fail 'PLUGIN_VERSION mismatch'
    test "$(awk '$1=="PLUGIN_NAME=" {print $2}' "$plugin/Makefile")" = external-nat ||
        fail 'PLUGIN_NAME mismatch'
    test -s "$plugin/pkg-descr"
    if grep -Eiq '(^|[^a-z])(lab|experimental|candidate|unqualified)([^a-z]|$)' "$plugin/Makefile" "$plugin/pkg-descr"; then
        fail 'Experimental package metadata'
    fi
    # shellcheck disable=SC2016
    php -r 'require $argv[1]; exit(\Clemon\ExternalNat\VerifiedBuild::FULL_VERSION === $argv[2] ? 0 : 1);' \
        "$plugin/src/$gate" "$version" || fail 'VerifiedBuild does not qualify this version'
}

case "$mode" in
    check) check_source; exit 0 ;;
    build) check_source ;;
    *) fail 'Usage: release.sh check|build X.Y.Z' ;;
esac

test "$(uname -s)-$(uname -m)" = FreeBSD-amd64 || fail 'Requires a FreeBSD amd64 builder'
test -z "${ENAT_DISPOSABLE_LAB:-}" || fail 'Lab environment'
test ! -e "$plugin/work" && test ! -e dist || fail 'Dirty package directory'
cp -R "${OPNSENSE_PLUGINS:?}/Mk" "$OPNSENSE_PLUGINS/Templates" .
# Use the upstream source-archive fallback even if the guest has Git installed.
# This checkout belongs to the plugin, not to the upstream plugins repository.
(cd "$plugin" && make GIT=/nonexistent check && make GIT=/nonexistent package)
pkgfile="$plugin/work/pkg/$expected"
test -s "$pkgfile" && test ! -L "$pkgfile" || fail 'Missing or linked package'
mkdir dist
tar -xOf "$pkgfile" +COMPACT_MANIFEST > manifest.json
jq -es --arg version "$version" --arg abi "FreeBSD:$(uname -r | cut -d. -f1):amd64" '
    length == 1 and (.[0] | .name == "os-external-nat" and .version == $version
    and .abi == $abi and (.comment | test("\\b(lab|experimental|candidate|unqualified)\\b"; "i") | not)
    and (.deps | keys | any(test("^php[0-9]+-sqlite3$"))))
' manifest.json >/dev/null || fail 'Unexpected package metadata'
tar -tf "$pkgfile" > entries
entry=$(grep -Fx -e "/usr/local/$gate" -e "usr/local/$gate" -e "./usr/local/$gate" entries)
tar -xOf "$pkgfile" "$entry" > packaged-gate.php
cmp "$plugin/src/$gate" packaged-gate.php || fail 'Packaged VerifiedBuild differs from source'
cp "$pkgfile" dist/
digest=$(sha256 -q "dist/$expected")
printf '%s  %s\n' "$digest" "$expected" > dist/SHA256SUMS
test "$(sha256 -q "$pkgfile")" = "$digest" || fail 'Package digest mismatch'
