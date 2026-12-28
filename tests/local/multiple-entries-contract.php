<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

// A scripted peer exercises request parsing and reservation identities, without enabling a device profile.
$mixed = example('static-multiple-entries');
$pure = example('static-sharing-profiles');
foreach ([$mixed, $pure] as $steps) {
    $revision = $steps[0]->response->body->revision;
    foreach ($steps as $step) {
        $req = $step->request;
        $out = $step->response->body;
        verify($out->apiVersion === 'v1' && $out->revision >= $revision);
        if ($req->method === 'POST') {
            $in = MappingRequest::parse($req->path, json_encode($req->body, JSON_THROW_ON_ERROR));
            verify($in->expectedRevision === $revision);
            if ($req->path === 'check') {
                $candidates = $in->candidates;
                foreach ($candidates as $entry) {
                    verify(MappingEntry::valid($entry) && $entry->mode === 'DNAT' && $entry->addressType === 'Static');
                }
                verify(array_column($out->results, 'decision') === array_fill(0, count($candidates), 'Allow'));
            } else {
                verify(validVersions($revision, $out->revision, $out->results) && !$out->risks);
                if ($in->upsert) {
                    verify(!$in->delete && array_column($in->upsert, 'mapping') == $candidates);
                } else {
                    $removed = array_column($out->results, null, 'mappingId');
                    verify(count($removed) === count($in->delete));
                    foreach ($in->delete as $id) {
                        verify($removed[$id]->outcome === 'Deleted'
                            && in_array('WithdrawalVerified', $removed[$id]->effects, true));
                    }
                }
            }
        }
        $revision = $out->revision;
    }
}
$observe = static function (object $step): array {
    $body = $step->response->body;
    verify($body->coverage->declarations && $body->coverage->runtime && $body->coverage->risks
        && !$body->risks && $body->protection->complete);
    $rows = [];
    foreach ($body->mappings as $row) {
        $rows[$row->mapping->mappingId] = $row;
    }
    verify(count($rows) === count($body->mappings));
    return $rows;
};
$cap = $mixed[0]->response->body;
verify(array_column($cap->profiles, 'multipleExternalEntries') === [['Combined']]);
verify($cap->limits->maxMappings === 4 && $cap->limits->maxEndpoints === 3);
$entries = array_column($mixed[1]->request->body->candidates, null, 'mappingId');
$results = array_column($mixed[2]->response->body->results, null, 'mappingId');
verify(array_keys($entries) === array_reverse(array_keys($results)));
$keys = array_map(static fn($entry) => MappingIdentity::reservations((array)$entry), $entries);
verify($keys['m-0'][0] === $keys['m-1'][0] && $keys['m-0'][1] !== $keys['m-1'][1]);
foreach (['m-0', 'm-1', 'm-e'] as $id) {
    $r = $results[$id];
    verify($r->outcome === 'Rejected' && $r->mappingVersion === null && !$r->effects
        && $r->reason === ($id === 'm-e' ? 'CapacityExceeded' : 'EntryConflict'));
}
$first = $observe($mixed[3]);
verify(count($first) === 4);
$addresses = ['m-a' => '10.40.0.2', 'm-b' => '10.40.0.3', 'm-c' => '10.40.0.2', 'm-d' => '10.40.0.3'];
foreach ($addresses as $id => $address) {
    verify($keys[$id][1] === $keys['m-a'][1] && $entries[$id] == $first[$id]->mapping);
    verify($entries[$id]->externalAddress === $address
        && $entries[$id]->externalPort === (in_array($id, ['m-a', 'm-b'], true) ? 56301 : 56302));
    verify($results[$id]->outcome === 'Accepted' && $results[$id]->mappingVersion === $first[$id]->mappingVersion);
    verify(count($first[$id]->endpoints) === ($id === 'm-d' ? 0 : 1));
}
$wait = $first['m-d'];
verify($results['m-d']->reason === 'CapacityExceeded' && $wait->phase === 'Active');
verify($wait->waiting == [(object)['address' => $wait->mapping->externalAddress, 'reason' => 'CapacityExceeded']]);
verify($mixed[4]->request->body->delete === ['m-c'] && $mixed[6]->request->body->delete === ['m-d']);
$next = $observe($mixed[5]);
$left = $observe($mixed[7]);
verify(count($next) === 3 && count($left) === 2 && !$observe($mixed[9]));
verify($next['m-d']->mappingVersion === $wait->mappingVersion && empty($next['m-d']->waiting)
    && $next['m-d']->endpoints[0]->endpointVersion > $mixed[4]->response->body->revision);
foreach (['m-a', 'm-b'] as $id) {
    verify($first[$id] == $next[$id] && $first[$id] == $left[$id]);
}

$profiles = $pure[0]->response->body->profiles;
verify(array_column($profiles, 'multipleExternalEntries') === [['Addresses'], ['Ports'], ['Addresses', 'Ports'], []]);
$first = $observe($pure[3]);
verify(count($first) === 6 && $first == $observe($pure[6]));
$probe = array_column($pure[4]->request->body->candidates, null, 'mappingId');
$rejected = array_column($pure[5]->response->body->results, null, 'mappingId');
foreach (['a-3', 's-3'] as $id) {
    verify($rejected[$id]->outcome === 'Rejected' && $rejected[$id]->reason === 'EntryConflict');
}
$left = $observe($pure[8]);
verify(count($left) === 4 && !$observe($pure[10]));
foreach (['a', 'p', 's'] as $prefix) {
    $one = $first["$prefix-1"]->mapping;
    $two = $first["$prefix-2"]->mapping;
    verify(MappingIdentity::reservations((array)$one)[1] === MappingIdentity::reservations((array)$two)[1]);
    verify(($one->externalAddress !== $two->externalAddress) === ($prefix === 'a'));
    verify(($one->externalPort !== $two->externalPort) === ($prefix !== 'a'));
    verify($left["$prefix-1"] == $first["$prefix-1"]);
}
verify(MappingIdentity::reservations((array)$probe['a-3'])[0] === MappingIdentity::reservations((array)$first['a-1']->mapping)[0]);
verify($probe['s-3']->externalAddress !== $first['s-1']->mapping->externalAddress
    && MappingIdentity::reservations((array)$probe['s-3'])[1] === MappingIdentity::reservations((array)$first['s-1']->mapping)[1]);
