#!/bin/bash
# Run only inside the disconnected QEMU host namespace, using ephemeral client files.
set -euo pipefail
[[ $ENAT_DISPOSABLE_LAB == 1 && -z $(ip route show default) && -z $(ip -6 route show default) ]]
[[ $(ip -o link | cut -d: -f2 | xargs) == 'lo wan0' ]]
grep -q 'via 10.40.0.2 dev wan0' <<<"$(ip -4 route get 10.50.0.10)"
examples=$(realpath "$(dirname "$0")/../../contracts/gateway/v1/examples")
cd /run/extnat
umask 077
out=$(mktemp)
trap 'unlink "$out"' EXIT
base=https://OPNsense.internal/api/external_nat/v1
request() {
    local role=$1 action=$2 expected=$3 code
    local -a args=()
    if [[ $# == 4 ]]; then
        args=(-H 'Content-Type: application/json' --data-binary "$4")
    fi
    code=$(curl -q -sS --noproxy '*' --connect-to OPNsense.internal:443:127.0.0.1:8443 \
        --max-time 60 --cacert lab.crt --netrc-file "$role.netrc" -H 'Accept: application/json' \
        "${args[@]}" -o "$out" -w '%{http_code}' "$base/$action")
    echo "$role $action HTTP $code"
    [[ $code == "$expected" ]]
}
expect() { jq -e "$1" "$out" >/dev/null || { echo "Failed assertion: $1" >&2; exit 1; }; }
revision() { jq -er '.revision | strings | select(test("^[0-9]+$"))' "$out"; }
observe() {
    request read observe 200
    expect '.coverage.runtime and .coverage.declarations and .coverage.risks'
    rev=$(revision)
}
empty_anchor() {
    observe
    expect '.mappings == [] and .risks == []'
}
sample() {
    jq -c --arg rev "$rev" ".steps[$2].request.body | .expectedRevision=\$rev" "$examples/$1.json"
}
remove_id() {
    request write apply 200 "$(jq -cn --arg rev "$rev" --arg id "$1" '{expectedRevision:$rev,upsert:[],delete:[$id]}')"
    expect '.results[0].outcome == "Deleted" and (.results[0].effects|index("WithdrawalVerified") != null)'
    [[ $(revision) -gt $rev ]]
}
probe() {
    local address=$1 source=$2 result=$3 actual
    if actual=$(sleep 0.4 | socat -T4 - TCP4:"$address",bind="$source",connect-timeout=2 2>"$out"); then
        [[ $actual == "$result" && $result != blocked ]]
    else
        [[ $result == blocked && -z $actual ]] && grep -Eq 'Connection timed out|Connection refused' "$out" || exit 1
    fi
    echo "$source -> $address $result"
}
match_a() {
    observe
    expect '.risks == [] and (.mappings|length) == 1 and (.mappings[0] |
        .phase == "Active" and .mapping.mappingId == "m-a" and
        (.endpoints[0] | .commit.result == "Succeeded" and .commit.appliedAt != null and
        .runtime.result == "Match" and (.runtime|has("rules")|not)))'
}
identity() {
    jq -c '[.revision,.mappings[0]|.]' "$out" | jq -c '.[1].endpoints[0].runtime |= del(.checkedAt)'
}
case "$1" in
denied)
    empty_anchor
    request read check 200 "$(sample local-denial 0)"
    expect '.results[0].decision == "Deny" and .results[0].reason == "LocalDenied"'
    request write apply 200 "$(sample local-denial 1)"
    expect '.results[0].outcome == "Rejected" and .results[0].reason == "LocalDenied" and .results[0].effects == []'
    [[ $(revision) == "$rev" ]]
    empty_anchor
    ;;
cycle)
    request read capabilities 200
    expect '.permissions == ["Read"]'
    request write capabilities 200
    expect '.permissions == ["Read","Write"] and .compatibility == "Unsupported" and .limits.maxMappings==2'
    request read interfaces 200 '{}'
    expect '.interfaces[0].state == "Ready" and .interfaces[0].addresses==[{"address":"10.40.0.2","state":"Available","category":"Private"}] and all(.interfaces[];has("device")|not)'
    request read interfaces 403 '{"queries":[{"interface":"lan","family":"IPv4"}]}'
    empty_anchor
    body=$(sample create-delete 1)
    request read apply 403 "$body"
    request settings apply 403 "$body"
    request settings observe 403
    request write apply 400 "$(sed 's/"mappingId":/"mappingId":"x","mappingId":/' <<<"$body")"
    request write apply 400 "$(jq -c '.delete={}' <<<"$body")"
    request write apply 400 "$(jq -c '.upsert[0] |= (.entry=.mapping|del(.mapping))' <<<"$body")"
    request write apply 400 "$(jq -c '.delete=["m-a"]' <<<"$body")"
    expect '.error.code == "DuplicateId"'
    for spec in 'externalPort=0 InvalidEntry' 'interface="" InvalidEntry' 'protocol="UDP" UnsupportedProfile' 'targetAddress="10.50.0.11" LocalDenied'; do
        request write apply 200 "$(jq -c ".upsert[0].mapping.${spec% *}" <<<"$body")"
        expect ".results[0].reason == \"${spec#* }\""
        request read check 200 "$(sample create-delete 0 | jq -c ".candidates[0].${spec% *}")"
        expect ".results[0].reason == \"${spec#* }\""
    done
    base_rev=$rev
    empty_anchor
    [[ $rev == "$base_rev" ]]
    request read check 200 "$(sample create-delete 0)"
    expect '.results[0].decision == "Allow"'
    request write apply 200 "$body"
    expect '.results[0].outcome == "Accepted" and (.results[0].effects | index("CommitSaved") != null)'
    match_a
    saved=$(identity)
    [[ $rev == "$((base_rev+2))" ]]
    request write apply 200 "$(sample create-delete 1)"
    expect '.results[0].outcome == "Unchanged" and .results[0].effects == []'
    match_a
    [[ $(identity) == "$saved" ]]
    request write apply 200 "$(sample create-delete 1 | jq -c '.upsert[0].mapping.targetPort=444')"
    expect '.results[0].reason == "IdMismatch"'
    probe 10.40.0.2:8443 10.40.0.1 A
    probe 10.40.0.2:8444 10.40.0.1 blocked
    probe 10.40.0.2:8443 10.40.0.3 blocked
    probe 10.50.0.10:443 10.40.0.1 blocked
    probe 10.50.0.11:443 10.40.0.1 blocked
    request write apply 200 "$(sample create-delete 3)"
    expect '.results[0].outcome == "Deleted" and .risks == []'
    empty_anchor
    probe 10.40.0.2:8443 10.40.0.1 blocked
    ;;
lost)
    empty_anchor
    body=$(sample lost-response 1)
    base_rev=$rev
    request read check 200 "$(sample lost-response 0)"
    expect '.results[0].decision == "Allow"'
    # Client intentionally discards the response. Only a fresh observation establishes success.
    curl -q -sS --noproxy '*' --connect-to OPNsense.internal:443:127.0.0.1:8443 \
        --max-time 60 --cacert lab.crt --netrc-file write.netrc -H 'Accept: application/json' \
        -H 'Content-Type: application/json' --data-binary "$body" -o /dev/null "$base/apply"
    match_a
    [[ $(jq -r '.mappings[0].baseRevision' "$out") == "$base_rev" ]]
    expect '(.mappings[0].mappingVersion|test("^[1-9][0-9]*$")) and
        (.mappings[0].endpoints[0].endpointVersion|test("^[1-9][0-9]*$"))'
    jq -e --argjson body "$body" '.mappings[0].mapping==$body.upsert[0].mapping' "$out" >/dev/null
    saved=$(identity)
    request write apply 409 "$body"
    expect '.error.code == "RevisionConflict"'
    match_a
    [[ $(identity) == "$saved" ]]
    remove_id m-a
    empty_anchor
    body=$(sample create-delete 1)
    remove_id m-a
    request write apply 409 "$body"
    empty_anchor
    ;;
pair)
    empty_anchor
    request write apply 200 "$(sample create-delete 1)"
    match_a
    request write apply 200 "$(sample local-denial 1)"
    expect '.results[0].outcome == "Accepted"'
    probe 10.40.0.2:8444 10.40.0.1 A2
    observe
    expect '(.mappings|length) == 2 and all(.mappings[]; .endpoints[0].runtime.result == "Match")'
    ;;
keep|missing)
    observe
    [[ $1 == keep ]] && expected=Match || expected=Missing
    expect "any(.mappings[]; .mapping.mappingId == \"m-b\" and .endpoints[0].runtime.result == \"$expected\")"
    old=$(jq -c '.mappings[]|select(.mapping.mappingId=="m-b")|[.mappingVersion,.endpoints[0].endpointVersion,.endpoints[0].commit]' "$out")
    remove_id m-a
    observe
    expect '(.mappings|length)==1 and .mappings[0].mapping.mappingId=="m-b" and .risks==[]'
    [[ $(jq -c '.mappings[0]|[.mappingVersion,.endpoints[0].endpointVersion,.endpoints[0].commit]' "$out") == "$old" ]]
    probe 10.40.0.2:8443 10.40.0.1 blocked
    [[ $1 == keep ]] && answer=A2 || answer=blocked
    probe 10.40.0.2:8444 10.40.0.1 "$answer"
    remove_id m-b
    empty_anchor
    ;;
batch)
    empty_anchor
    body=$(sample create-delete 1 | jq -c '.upsert += [(.upsert[0]|.mapping.mappingId="other")]')
    request write apply 200 "$body"
    expect 'all(.results[];.reason=="EntryConflict")'
    request write apply 200 "$(jq -c '.upsert[0].mapping.targetPort=0' <<<"$body")"
    expect '.results[0].reason=="InvalidEntry" and .results[1].outcome=="Accepted"'
    observe
    request write apply 200 "$(sample create-delete 1)"
    expect '.results[0].reason=="EntryConflict"'
    remove_id other
    empty_anchor
    ;;
bulk)
    observe
    request write apply 200 "$(sample create-delete 3 | jq -c '.delete+=["m-b"]')"
    expect '(.results|length)==2 and all(.results[];.outcome=="Deleted")'
    empty_anchor
    ;;
duplicate)
    observe
    expect '.mappings[0].phase=="Stopped" and
        ([.mappings[0].deviations[].targetAddress]|sort)==["10.50.0.10","10.50.0.11"] and
        all(.mappings[0].deviations[];.withdrawal=="Verified") and
        .mappings[1].endpoints[0].runtime.result=="Match"'
    observe
    expect 'any(.mappings[0].deviations[];.targetAddress=="10.50.0.11")'
    ;;
mixed)
    request read observe 200
    expect '(.coverage.runtime|not) and .mappings[0].phase=="Stopped"
        and .mappings[0].deviations[0].targetAddress=="10.50.0.11"
        and .mappings[0].deviations[0].withdrawal=="Pending"
        and .mappings[1].endpoints[0].runtime.result=="Match"'
    rev=$(revision)
    request write apply 200 "$(sample create-delete 3)"
    expect '.results[0].outcome=="Unknown" and (.results[0].effects|index("RecoveryBlocked")!=null)
        and (.results[0].effects|index("RevisionAdvanced")!=null)'
    ;;
drift)
    observe
    expect '.mappings[0].phase=="Stopped" and .mappings[0].mapping.targetAddress=="10.50.0.10"
        and .mappings[0].deviations[0].targetAddress=="10.50.0.11"
        and .mappings[0].deviations[0].withdrawal=="Verified"
        and .mappings[1].endpoints[0].runtime.result=="Match"'
    probe 10.40.0.2:8443 10.40.0.1 blocked
    probe 10.40.0.2:8444 10.40.0.1 A2
    ;;
uncertain)
    request read observe 200
    expect '(.coverage.runtime|not) and (.mappings|length)==2 and
        all(.mappings[];.endpoints[0].runtime.result=="Unknown")'
    rev=$(revision)
    remove_id m-a
    probe 10.40.0.2:8443 10.40.0.1 blocked
    probe 10.40.0.2:8444 10.40.0.1 A2
    ;;
busy)
    rev=$2
    request write apply 503 "$(sample create-delete 3)"
    ;;
recover)
    observe
    expect '.mappings[0].phase=="Active" and .mappings[0].endpoints[0].commit.result=="Failed"
        and .mappings[0].endpoints[0].runtime.result=="Missing" and .risks==[]'
    remove_id m-a
    empty_anchor
    probe 10.40.0.2:8443 10.40.0.1 blocked
    ;;
*) exit 2 ;;
esac
echo "$1 passed"
