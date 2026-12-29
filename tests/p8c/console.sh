#!/bin/sh
set -eu
test -f /.dockerenv && test "$(uname -s)" = Linux || exit 2
umask 077
admin=/usr/local/opnsense/scripts/external-nat/admin.php
db=/usr/local/var/external-nat/state.sqlite
cli() { php "$admin" "$@"; }
reject() {
    if cli "$@" >/tmp/result 2>/tmp/error; then exit 1; fi
    test ! -s /tmp/result
    if grep -qE '/tmp/|/usr/local/|Stack trace' /tmp/error; then exit 1; fi
}
mkdir /tmp/private
cd /tmp/private
reject backup "$PWD/absent"
cli initialize-new >/dev/null
sha256sum "$db" >live.sha
cli backup "$PWD/saved" >meta
cli verify-backup "$PWD/saved" >checked
cmp meta checked
cli compare-backup "$PWD/saved" | grep -q '"stateUnchanged":true'
reject backup "$PWD/saved"
reject verify-backup "$PWD/missing"
reject prepare-restore "$PWD/saved" "$PWD/saved/work" 0
reject prepare-restore "$PWD/saved" "$PWD/staged" 1
cli prepare-restore "$PWD/saved" "$PWD/staged" 0 >prepared
grep -q '"installed":false' prepared
grep -q '"emergencyDisabled":true' prepared
cli verify-backup "$PWD/staged/ready" >checked
grep -q '"revision":"1"' checked
reject reset-restore-evidence 0
reject detach-anchors 0 --handoff-complete
reject verify-uninstall
sha256sum -c live.sha
echo 'P8C console checks passed'
