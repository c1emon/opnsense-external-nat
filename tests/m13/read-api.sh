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
        request read 400 '{"queries":[{"interface":"lan","family":"IPv4"}]}'
        request read 400 '{"queries":[{"interface":"lan","interface":"wan","family":"IPv4"}]}'
        request read 400 '{"queries":{"0":{"interface":"wan","family":"IPv4"}}}'
        request read 200 '{"queries":[{"interface":"wan","family":"IPv4"}]}'
        jq -e '(.interfaces | length) == 1 and .interfaces[0].family == "IPv4"' "$out" >/dev/null
        request read 200 "$query"
        jq -e --arg device "${ENAT_LAB_WAN:-vtnet0}" '.apiVersion == "v1" and (.revision|type) == "string" and (.interfaces|length) == 2
            and all(.interfaces[]; .interface == "wan" and .device == $device and .link == "Up")
            and (.interfaces[0] | .complete and .family == "IPv4" and .readiness == "Ready"
            and any(.addresses[]; .address == "10.40.0.2" and .prefixLength == 24))
            and (.interfaces[1] | .family == "IPv6" and .complete and .readiness == "Ready"
            and any(.addresses[]; .address == "2001:db8:2::1" and .prefixLength == 64
                and .flags.temporary == false and .validLifetime.kind == "Infinite"
                and .preferredLifetime.kind == "Infinite" and (has("validUntil") | not)))' "$out" >/dev/null
        jq -c '.interfaces[] | {family,link,readiness,complete},.addresses[]' "$out"
        ;;
    mixed)
        request read 200 "$query"
        jq -e '.interfaces[1] | .family == "IPv6" and .complete
            and any(.addresses[]; .address == "2001:db8:2::18" and .prefixLength == 80
                and .preferredLifetime.kind == "Finite" and .preferredLifetime.seconds > 0
                and .validLifetime.kind == "Infinite" and .validLifetime.seconds == null)
            and any(.addresses[]; (.address | startswith("2001:db8:8:")) and .flags.temporary == true)
            and any(.addresses[]; (.address | startswith("2001:db8:8:")) and .flags.temporary == false)' "$out" >/dev/null
        ;;
    down)
        request read 200 "$query"
        jq -e '(.interfaces|length) == 2 and all(.interfaces[];
            .link == "Down" and .readiness == "NotReady" and .complete == false
            and (.reasons | index("EvidenceIncomplete") != null))' "$out" >/dev/null
        ;;
    unavailable)
        request read 503 "$query"
        jq -e '.error.code == "EvidenceIncomplete" and (has("interfaces")|not)' "$out" >/dev/null
        ;;
    *) exit 2 ;;
esac
