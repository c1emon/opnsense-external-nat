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
# No product files are installed here. Keep local protection visible and fail capability confirmation.
code=0
cli status >status 2>error || code=$?
test "$code" = 1
grep -q 'Product metadata unavailable' error
php -r '
    $data = json_decode(file_get_contents("status"), true, 16, JSON_THROW_ON_ERROR);
    exit($data["revision"] === "0" && $data["protection"]["complete"] && !$data["protection"]["emergencyDisabled"]
        && $data["compatibility"] === null && !$data["profiles"] && $data["changeToken"] === null
        && $data["retries"] === [] && $data["health"] === "Unknown" ? 0 : 1);
'
sha256sum "$db" >live.sha
php /work/queries.php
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
