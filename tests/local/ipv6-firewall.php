<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

// These are simulated peer transcripts. Parsing and identity do not certify PF or enable a profile.
$direct = example('ipv6-firewall');
$switch = example('ipv6-mode-switch');
foreach ([$direct, $switch] as $steps) {
    foreach ($steps as $step) {
        if (isset($step->event) || $step->request->method !== 'POST') {
            continue;
        }
        $request = $step->request;
        $raw = json_encode($request->body, JSON_THROW_ON_ERROR);
        if ($request->path === 'interfaces') {
            verify($steps === $switch && array_keys(InterfaceQuery::queries($raw)) === ['wan/IPv6']);
            continue;
        }
        $in = MappingRequest::parse($request->path, $raw);
        foreach ($in->candidates ?? array_column($in->upsert, 'mapping') as $entry) {
            verify(MappingEntry::valid($entry));
            if ($entry->mode === 'Firewall') {
                verify(IpAddress::category($entry->targetAddress) === 'GlobalUnicast');
            }
        }
    }
}

$invalid = $direct[1]->invalidCandidates;
verify(count($invalid) === 8);
foreach ($invalid as $entry) {
    verify(!MappingEntry::valid($entry) || IpAddress::category($entry->targetAddress) !== 'GlobalUnicast', $entry->mappingId);
}
$profiles = $direct[0]->response->body->profiles;
verify(count($profiles) === 2 && array_column($profiles, 'protocol') === ['TCP', 'UDP']);
foreach ($profiles as $profile) {
    verify($profile->family === 'IPv6' && $profile->mode === 'Firewall'
        && $profile->addressType === 'Direct' && $profile->multipleExternalEntries === []);
}
$check = $direct[2];
$entries = array_column($direct[3]->request->body->upsert, 'mapping');
verify(count($entries) === 2 && $entries == array_slice($check->request->body->candidates, 0, 2));
verify(array_column($entries, 'protocol') === ['TCP', 'UDP']);
foreach ($entries as $entry) {
    verify($entry->interface === 'wan' && $entry->mode === 'Firewall' && $entry->addressType === 'Direct');
    verify($entry->targetAddress === '2606:4700:ffff::40' && $entry->targetPort === 443);
}
[$tcp, $udp] = $entries;
$denied = $check->response->body->results[2];
verify($denied->mappingId === $check->request->body->candidates[2]->mappingId
    && $denied->decision === 'Deny' && $denied->reason === 'LocalDenied');
$keys = MappingIdentity::reservations((array)$tcp);
verify(!array_intersect($keys, MappingIdentity::reservations((array)$udp)));
verify($direct[5]->request->body->delete === [$udp->mappingId]);
verify($direct[6]->response->body->mappings == [$direct[4]->response->body->mappings[0]]);
verify($direct[7]->request->body->delete === [$tcp->mappingId] && !$direct[8]->response->body->mappings);

// A different external port and mapping ID still reserve the same TCP target.
$profiles = $switch[0]->response->body->profiles;
verify(array_column($profiles, 'protocol') === ['TCP', 'UDP', 'TCP']);
verify(array_column($profiles, 'mode') === ['DNAT', 'DNAT', 'Firewall']);
verify(array_column($profiles, 'addressType') === ['Static', 'Static', 'Direct']);
$nat = $switch[1]->response->body->mappings[0]->mapping;
verify($nat->mode === 'DNAT' && $nat->externalPort === 8443 && $nat->mappingId !== $tcp->mappingId);
verify(array_intersect($keys, MappingIdentity::reservations((array)$nat)) === [1 => $keys[1]]);
foreach ([[2, 6, $nat, $tcp], [9, 13, $tcp, $nat]] as [$delete, $next, $from, $to]) {
    $remove = $switch[$delete]->request->body;
    verify($remove->upsert === [] && $remove->delete === [$from->mappingId]);
    $partial = $switch[$delete + 1]->response->body;
    $clean = $switch[$delete + 2]->response->body;
    verify(!$partial->coverage->runtime && !$partial->mappings);
    verify($clean->coverage->runtime && $clean->coverage->declarations && $clean->coverage->risks
        && $clean->protection->complete && !$clean->risks && !$clean->mappings);
    $check = $switch[$next]->request->body;
    $create = $switch[$next + 1]->request->body;
    verify($check->expectedRevision === $clean->revision && $check->candidates == [$to]);
    verify($create->expectedRevision === $clean->revision && $create->delete === []
        && array_column($create->upsert, 'mapping') == [$to]);
}
