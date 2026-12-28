#!/bin/sh
# Only on a fresh isolated guest. Run in the extracted, verified source tree.
set -eu
test "${ENAT_DISPOSABLE_LAB:-}" = 1
test "$(uname -m)" = amd64
test ! -e /usr/local/var/external-nat
test ! -e net/external-nat/work
test -f Mk/plugins.mk
test -d Templates
test ! -e lab
if pkg info -e os-external-nat; then exit 1; fi
gate=net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/VerifiedBuild.php
grep -q 'const FULL_VERSION = null;' "$gate"
grep -Fq 'const PROFILES = [];' "$gate"
php tests/m4a2/wan.php
ifconfig vtnet1 inet 10.40.0.2/24
ifconfig vtnet1 inet6 -ifdisabled
ifconfig vtnet1 inet6 fd40::2/64 alias
mkdir lab
cp -R Mk Templates net lab/
cp tests/m4a5/VerifiedBuild.php "lab/$gate"
pkg=net/external-nat/work/pkg/os-external-nat-0.10.0.pkg
for root in . lab; do
    (cd "$root/net/external-nat" && make check && make package)
    sha256 "$root/$pkg"
done
a=/usr/local/opnsense/scripts/external-nat/admin.php
pkg add "$pkg"
pkg check -s os-external-nat
php "$a" initialize-new
php "$a" enable-anchors 0
configctl filter reload
php /usr/local/opnsense/scripts/external-nat/inspect.php
php "$a" inspect-anchors
installed=/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/VerifiedBuild.php
cmp "$gate" "$installed"
pkg add -f "lab/$pkg"
test "$(pkg query %v os-external-nat)" = 0.10.0
pkg check -s os-external-nat
cmp "lab/$gate" "$installed"
configctl cron restart
crontab -l | grep -F '/usr/local/sbin/configctl -d external-nat inspect'
php /usr/local/opnsense/scripts/external-nat/inspect.php
php "$a" inspect-anchors
