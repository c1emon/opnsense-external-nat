<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

// Parse requests with the plugin. Responses belong to the scripted peer, not the installed profile.
$discovery = example('discovery');
foreach ([2 => [], 3 => ['wan/IPv6']] as $i => $keys) {
    $req = $discovery[$i]->request;
    verify($req->path === 'interfaces' && $req->method === 'POST');
    verify(array_keys(InterfaceQuery::queries(json_encode($req->body, JSON_THROW_ON_ERROR))) === $keys);
}
$families = array_column($discovery[2]->response->body->interfaces, null, 'family');
verify($families['IPv4']->state === 'Ready' && $families['IPv4']->addresses[0]->state === 'Available');
verify($families['IPv6']->state === 'NotReady' && $families['IPv6']->reasons === ['AddressStabilizing']
    && $families['IPv6']->addresses[0]->state === 'Stabilizing');
$unknown = $discovery[3]->response->body->interfaces;
verify(count($unknown) === 1 && $unknown[0]->interface === 'wan' && $unknown[0]->family === 'IPv6'
    && $unknown[0]->state === 'Unknown' && !$unknown[0]->addresses && $unknown[0]->reasons === ['ObservationFailed']);

$v6 = example('dynamic-follow');
$cap = array_shift($v6);
verify($cap->request->path === 'capabilities' && $cap->response->body->limits->maxEndpoints === 1);
$create = $v6[1]->request->body;
$mapping = $create->upsert[0]->mapping;
foreach ([0 => 'check', 1 => 'apply'] as $i => $path) {
    $req = $v6[$i]->request;
    verify($req->path === $path && $req->method === 'POST');
    $in = MappingRequest::parse($path, json_encode($req->body, JSON_THROW_ON_ERROR));
    $entry = $in->candidates[0] ?? $in->upsert[0]->mapping;
    verify($entry->addressType === 'Dynamic' && $entry->externalAddress === '' && MappingEntry::valid($entry));
    verify(!MappingEntry::valid((object)(['mode' => 'Firewall'] + (array)$entry)));
    $wire = $req->body->candidates[0] ?? $req->body->upsert[0]->mapping;
    verify($wire == $mapping && !property_exists($wire, 'externalAddress'));
    foreach ([null, '', $families['IPv6']->addresses[0]->address] as $address) {
        $wire->externalAddress = $address;
        rejects(fn() => MappingRequest::parse($path, json_encode($req->body, JSON_THROW_ON_ERROR)));
        unset($wire->externalAddress);
    }
}
$apply = $v6[1]->response->body;
$accepted = $apply->results[0];
$decision = $v6[0]->response->body->results[0];
verify($decision->mappingId === $mapping->mappingId && $decision->decision === 'Allow');
verify(validVersions($create->expectedRevision, $apply->revision, $apply->results) && !$apply->risks
    && $accepted->mappingId === $mapping->mappingId && $accepted->outcome === 'Accepted'
    && $accepted->reason === 'WaitingForAddress');

$observe = static function (array $steps, string $family): array {
    $rows = [];
    foreach ($steps as $step) {
        if (($step->request->path ?? null) !== 'observe') {
            continue;
        }
        $out = $step->response->body;
        verify($out->coverage->declarations && $out->coverage->runtime && $out->coverage->risks
            && $out->protection->complete && !$out->risks && count($out->mappings) === 1);
        $row = $out->mappings[0];
        $first = $rows[0] ?? $row;
        verify($row->mapping->family === $family && $row->mapping->addressType === 'Dynamic'
            && !property_exists($row->mapping, 'externalAddress') && $row->mapping == $first->mapping
            && $row->mappingVersion === $first->mappingVersion && $row->baseRevision === $first->baseRevision
            && $row->phase === 'Active' && !$row->deviations);
        foreach ($row->endpoints as $ep) {
            verify(IpAddress::family($ep->address) === $family && $ep->endpointVersion >= $row->mappingVersion
                && $ep->endpointVersion <= $out->revision && $ep->commit->result === 'Succeeded'
                && $ep->runtime->result === 'Match' && !$ep->reasons);
            $applied = strtotime($ep->commit->appliedAt);
            verify($applied !== false && strtotime($ep->runtime->checkedAt) >= $applied);
        }
        $rows[] = $row;
    }
    return $rows;
};
$retained = static function (object $old, object $new): void {
    // A later runtime check can update checkedAt without replacing the endpoint.
    verify($old->address === $new->address && $old->endpointVersion === $new->endpointVersion
        && $old->commit->appliedAt === $new->commit->appliedAt);
};
$reopened = static function (object $old, object $new, string $after): void {
    verify($old->address === $new->address && $new->endpointVersion > $old->endpointVersion
        && $new->endpointVersion > $after && strtotime($new->commit->appliedAt) > strtotime($old->commit->appliedAt));
};

[$initial, $partial, $both, $left, $back] = $observe($v6, 'IPv6');
verify($initial->mapping == $mapping && $initial->mappingVersion === $accepted->mappingVersion
    && $initial->baseRevision === $create->expectedRevision && $initial->reasons === ['WaitingForAddress']
    && !$initial->endpoints && empty($initial->waiting));
verify(count($partial->endpoints) === 1 && count($partial->waiting) === 1
    && $partial->waiting[0]->reason === 'CapacityExceeded' && !$partial->reasons);
$one = $partial->endpoints[0];
$two = $partial->waiting[0]->address;
verify($one->endpointVersion > $v6[2]->response->body->revision && $one->address !== $two
    && count($both->endpoints) === 2 && empty($both->waiting));
$active = array_column($both->endpoints, null, 'address');
$retained($one, $active[$one->address]);
verify($active[$two]->endpointVersion > $v6[4]->response->body->revision);
verify(count($left->endpoints) === 1 && empty($left->waiting) && !$left->reasons);
$retained($active[$two], $left->endpoints[0]);
$returned = array_column($back->endpoints, null, 'address');
verify(count($back->endpoints) === 2 && empty($back->waiting));
$retained($active[$two], $returned[$two]);
$reopened($one, $returned[$one->address], $v6[8]->response->body->revision);

$v4 = example('dynamic-ipv4-ambiguity');
[$before, $ambiguous, $stableWait, $after] = $observe($v4, 'IPv4');
foreach ([$before, $after] as $open) {
    verify(count($open->endpoints) === 1 && !$open->reasons && empty($open->waiting));
}
verify($ambiguous->reasons === ['AddressAmbiguous'] && !$ambiguous->endpoints && empty($ambiguous->waiting));
verify($stableWait->reasons === ['Stabilizing'] && !$stableWait->endpoints && empty($stableWait->waiting));
verify($v4[3]->response->body->revision > $v4[1]->response->body->revision);
$reopened($before->endpoints[0], $after->endpoints[0], $v4[5]->response->body->revision);
