#!/bin/sh
# Each row starts from a fresh simulated store. A failed workload aborts the series.
set -eu
cd "$(dirname "$0")"
sample() {
    for mode in plain plain plain trace; do
        sh run.sh "$mode" "$@"
    done
}
for batch in 1 2 8; do
    sample 0 "$batch" static
done
for stock in 10 50 100; do
    sample "$stock" 1 static
    sample "$stock" 8 static
done
sample 0 8 dynamic
sample 0 8 mixed
sample 500 8 static
