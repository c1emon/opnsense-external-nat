<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

// Wire parsing and reservation identity only. The transcript does not grant a device capability.
$steps = example('static-dual-stack');
$queries = [];
foreach ($steps as $step) {
    $request = $step->request;
    if ($request->method !== 'POST') {
        continue;
    }
    $raw = json_encode($request->body, JSON_THROW_ON_ERROR);
    if ($request->path === 'interfaces') {
        $queries[] = array_keys(InterfaceQuery::queries($raw));
    } else {
        MappingRequest::parse($request->path, $raw);
    }
}
verify($queries === [['wan/IPv4', 'wan/IPv6'], ['wan/IPv6']]);
$partial = array_column($steps[1]->response->body->interfaces, 'state', 'family');
verify(count($partial) === 2 && $partial['IPv4'] === 'Ready' && $partial['IPv6'] === 'Unknown');
$retry = $steps[2]->response->body->interfaces;
verify(count($retry) === 1 && $retry[0]->family === 'IPv6' && $retry[0]->state === 'Ready');

$entries = $steps[3]->request->body->candidates;
verify(count($entries) === 4 && array_column($steps[4]->request->body->upsert, 'mapping') == $entries);
$keys = $ids = [];
foreach ($entries as $entry) {
    $v4 = $entry->family === 'IPv4';
    verify($v4 || $entry->family === 'IPv6');
    verify($entry->mode === 'DNAT' && $entry->addressType === 'Static' && $entry->interface === 'wan');
    verify($entry->externalAddress === ($v4 ? '10.40.0.2' : 'fd40::2') && $entry->externalPort === 56301);
    verify($entry->targetAddress === ($v4 ? '10.92.0.40' : 'fd92::40') && $entry->targetPort === 56301);
    $ids[$entry->family][$entry->protocol] = $entry->mappingId;
    $reservations = MappingIdentity::reservations((array)$entry);
    verify(count($reservations) === 2 && !array_intersect($reservations, $keys));
    array_push($keys, ...$reservations);
}
foreach (['IPv4', 'IPv6'] as $family) {
    verify(isset($ids[$family]['TCP'], $ids[$family]['UDP']));
}

$observed = static function (int $i) use ($steps): array {
    $body = $steps[$i]->response->body;
    verify($body->coverage->runtime && $body->coverage->declarations && $body->coverage->risks && !$body->risks);
    $rows = [];
    foreach ($body->mappings as $row) {
        $rows[$row->mapping->mappingId] = $row;
    }
    verify(count($rows) === count($body->mappings));
    return $rows;
};
$both = $observed(5);
$v4 = $observed(7);
$again = $observed(10);
$v6 = $observed(12);
verify(count($both) === 4 && count($again) === 4 && count($v4) === 2 && count($v6) === 2 && !$observed(14));
foreach ($ids['IPv4'] as $id) {
    verify(isset($v4[$id]) && $v4[$id] == $both[$id] && $v4[$id] == $again[$id]);
}
$newer = static fn($next, $old): bool => MappingRecord::version($next) && MappingRecord::version($old)
    && (strlen($next) > strlen($old) || (strlen($next) === strlen($old) && strcmp($next, $old) > 0));
foreach ($ids['IPv6'] as $id) {
    verify(isset($v6[$id]) && $v6[$id] == $again[$id] && $v6[$id]->mapping == $both[$id]->mapping);
    verify($newer($v6[$id]->mappingVersion, $both[$id]->mappingVersion)
        && $newer($v6[$id]->endpoints[0]->endpointVersion, $both[$id]->endpoints[0]->endpointVersion));
}
