#!/bin/sh
# Run from the repository root with sha256sum available.
set -eu
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
dir="$tmp/dist"
mkdir "$dir"
pkg=os-external-nat-1.2.3.pkg
sums="$dir/SHA256SUMS"
verify() { sh scripts/verify-dist.sh 1.2.3 "$dir" "$@"; }
reject() {
    step=$1
    shift
    if "$@" > "$tmp/out" 2>/dev/null || [ -s "$tmp/out" ]; then
        echo "Expected rejection with empty stdout for $step" >&2
        exit 1
    fi
}

printf 'offline fixture' > "$dir/$pkg"
(cd "$dir" && sha256sum "$pkg") > "$sums"
digest=$(sha256sum "$sums")
digest=${digest%% *}
[ "$(verify)" = "$digest" ]
[ "$(verify "$digest")" = "$digest" ]
reject empty verify ''
reject mismatch verify "$(printf '%064d' 0)"
reject version sh scripts/verify-dist.sh 1.2.4 "$dir"
mkdir "$dir/.extra"
reject hidden verify
rmdir "$dir/.extra"
mv "$sums" "$tmp/original"
ln -s "$tmp/original" "$sums"
reject symlink verify
rm "$sums"
reject missing verify
cat "$tmp/original" "$tmp/original" > "$sums"
reject duplicate verify
mv "$tmp/original" "$sums"
printf 'changed' >> "$dir/$pkg"
reject changed verify
echo 'verify-dist tests passed'
