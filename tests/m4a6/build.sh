#!/bin/sh
# Same dual build and installation checks as 5g. Only the lab gate changes.
set -eu
test "$(grep -Fc 'tests/m4a5/VerifiedBuild.php' tests/m4a5/build.sh)" = 1
script=$(sed 's|tests/m4a5/VerifiedBuild.php|tests/m4a6/VerifiedBuild.php|' tests/m4a5/build.sh)
sh -ec "$script"
