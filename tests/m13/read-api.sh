#!/bin/bash
# Run inside the disconnected QEMU wrapper with the M1.2 TLS pin.
set -euo pipefail
umask 077
[[ $(ls /sys/class/net) == lo ]]
[[ -z $(ip route show default) && -z $(ip -6 route show default) ]]
cd /run/extnat
test -s lab.crt
out=$(mktemp ./facts.XXXXXX)
trap 'rm -f "$out"' EXIT
request() {
    local role=$1 expected=$2 body=$3 code
    code=$(curl -q -sS --noproxy '*' --connect-to OPNsense.internal:443:127.0.0.1:8443 \
        --max-time 20 --cacert lab.crt --netrc-file "$role.netrc" \
        -H 'Accept: application/json' -H 'Content-Type: application/json' \
        --data-binary "$body" -o "$out" -w '%{http_code}' https://OPNsense.internal/api/external_nat/v1/interfaces)
    echo "$role interfaces HTTP $code"
    [[ $code == "$expected" ]]
}
query='{"queries":[{"interface":"wan","family":"IPv4"},{"interface":"wan","family":"IPv6"}]}'
case $1 in
    naming)
        for pair in read:external_nat legacy:external_nat read:externalnat; do
            role=${pair%:*}
            module=${pair#*:}
            code=$(curl -q -sS --noproxy '*' --connect-to OPNsense.internal:443:127.0.0.1:8443 \
                --max-time 20 --cacert lab.crt --netrc-file "$role.netrc" -H 'Accept: application/json' \
                -o "$out" -w '%{http_code}' "https://OPNsense.internal/api/$module/v1/status")
            echo "$pair status HTTP $code"
            if [[ $pair == read:external_nat ]]; then
                [[ $code == 200 ]]
                jq -e '.apiVersion == "v1" and (.revision | type == "string")' "$out" >/dev/null
            else
                [[ $code == 403 ]]
                jq -e 'has("revision") == false and has("capacity") == false' "$out" >/dev/null
            fi
        done
        ;;
    denied)
        request read 403 "$query"
        jq -e '.error.code == "LocalDenied" and (has("interfaces")|not)' "$out" >/dev/null
        ;;
    allowed)
        request settings 403 "$query"
        request read 403 '{"queries":[{"interface":"lan","family":"IPv4"}]}'
        request read 400 '{"queries":[{"interface":"lan","interface":"wan","family":"IPv4"}]}'
        request read 400 '{"queries":{"0":{"interface":"wan","family":"IPv4"}}}'
        request read 200 '{"queries":[{"interface":"wan","family":"IPv4"}]}'
        jq -e '(.interfaces | length) == 1 and .interfaces[0].family == "IPv4"' "$out" >/dev/null
        request read 200 "$query"
        jq -e '.apiVersion=="v1" and (.interfaces|length)==2 and
            all(.interfaces[]; .interface=="wan" and (has("device")|not) and
            (has("link")|not) and .addresses==[])' "$out" >/dev/null
        ;;
    mixed|down|unavailable)
        # Raw address properties are now tested at the local probe boundary only.
        request read 200 "$query"
        jq -e '(.interfaces|length)==2 and all(.interfaces[]; .addresses==[])' "$out" >/dev/null
        if [[ $1 == unavailable ]]; then
            jq -e 'all(.interfaces[]; .state=="Unknown")' "$out" >/dev/null
        fi
        ;;
    *) exit 2 ;;
esac
