#!/bin/sh
# In the pristine, isolated OPNsense guest, using an already verified source tar.
set -eu
test "${ENAT_DISPOSABLE_LAB:-}" = 1
test ! -e /usr/local/var/external-nat
test ! -e net/external-nat/work
test "$(uname -m)" = amd64
if pkg info -e os-external-nat; then exit 1; fi
php tests/m4a2/wan.php
ifconfig vtnet1 inet 10.40.0.2/24
ifconfig vtnet1 inet6 -ifdisabled
ifconfig vtnet1 inet6 fd40::2/64 alias
(cd net/external-nat && make check && make package)
pkg=net/external-nat/work/pkg/os-external-nat-0.9.0.pkg
sha256 "$pkg"
pkg add "$pkg"
test "$(pkg query %v os-external-nat)" = 0.9.0
pkg check -s os-external-nat
a=/usr/local/opnsense/scripts/external-nat/admin.php
php "$a" initialize-new
php "$a" enable-anchors 0
configctl filter reload
php /usr/local/opnsense/scripts/external-nat/inspect.php
php "$a" inspect-anchors
