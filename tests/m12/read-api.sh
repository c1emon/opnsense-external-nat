#!/bin/bash
# Disposable, disconnected lab only. Neither client may have a default route.
set -euo pipefail
umask 077
interfaces=$(ls /sys/class/net)
[[ $interfaces == lo ]]
case ${ENAT_LAB_TRANSPORT:-namespace} in
    namespace)
        ip -n client link show lo >/dev/null
        network=(-n client)
        client=(ip netns exec client curl -q --resolve OPNsense.internal:443:192.0.2.1)
        ;;
    loopback)
        network=()
        client=(curl -q --connect-to OPNsense.internal:443:127.0.0.1:8443)
        ;;
    *) exit 2 ;;
esac
route4=$(ip "${network[@]}" route show default)
route6=$(ip "${network[@]}" -6 route show default)
[[ -z $route4 && -z $route6 ]]
cd /run/extnat
test -s lab.crt
out=$(mktemp ./reply.XXXXXX)
trap 'rm -f "$out"' EXIT

request() {
    local role=$1 path=$2 expected=$3 method=${4:-GET} code
    local options=()
    if [[ $# -eq 5 ]]; then
        options=(-H 'Content-Type: application/json' --data-binary "$5")
        # 26.7 rejects this GET in the web server. HTTP/2 may reset the stream.
        if [[ $method == GET ]]; then
            options+=(--http1.1)
        fi
    fi
    code=$("${client[@]}" -sS --max-time 20 --noproxy '*' \
        -H 'Accept: application/json' --cacert lab.crt --netrc-file "$role.netrc" \
        -X "$method" "${options[@]}" -o "$out" -w '%{http_code}' \
        "https://OPNsense.internal/api/external_nat/$path")
    printf '%s %s %s HTTP %s\n' "$role" "$method" "$path" "$code"
    [[ $code == "$expected" ]]
}

request read settings/get 403
if [[ ${1:-} == unavailable ]]; then
    request settings settings/get 503
    jq -e '.error == "EvidenceIncomplete" and (has("capacity") | not)' "$out" >/dev/null
    for path in v1/capabilities v1/status; do
        request read "$path" 503
        jq -e '.apiVersion == "v1" and .revision == null and .error.code == "EvidenceIncomplete"
            and (has("capacity") | not)' "$out" >/dev/null
    done
    exit 0
fi
request settings settings/get 200
jq -e '.registerAnchors | type == "boolean"' "$out" >/dev/null
revision=$(jq -er '.revision | strings | select(test("^(0|[1-9][0-9]*)$"))' "$out")
limit=$(jq -er '.capacity | tonumber' "$out")
for path in v1/capabilities v1/status; do
    request settings "$path" 403
    request read "$path" 200
    jq -e --arg revision "$revision" '.apiVersion == "v1" and .revision == $revision' "$out" >/dev/null
    if [[ $path == v1/capabilities ]]; then
        jq -e '.apiVersions == [] and .cleanupVersions == [] and .profiles == [] and
            .addressFacts == [] and .permissions == ["Read"] and
            (.platformVersion | startswith("26.7")) and (.pluginVersion | length > 0)' "$out" >/dev/null
    else
        jq -e --argjson limit "$limit" '.health == "Unknown" and .protection.complete == false and
            .capacity.limit == $limit and .capacity.used == null and
            (.reasons | index("EvidenceIncomplete") != null)' "$out" >/dev/null
    fi
    request read "$path" 405 POST '{}'
    request read "$path" 400 GET '{}'
    if grep -qi '<html' "$out"; then
        echo "GET body refused by the HTTP front end"
    else
        jq -e '.apiVersion == "v1" and .error.code == "InvalidRequest" and (has("capacity") | not)' "$out" >/dev/null
    fi
done
