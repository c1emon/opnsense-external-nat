<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';
require __DIR__ . '/../support/legacy.php';

$steps = example('ipv6-firewall');
[$tcp, $udp] = $steps[3]->request->body->upsert;
$vip = $tcp->mapping->targetAddress;
$direct = ['name' => 'vip', 'enabled' => true, 'families' => ['IPv6'], 'modes' => ['Firewall'],
    'protocols' => ['TCP', 'UDP'], 'addressTypes' => ['Direct'], 'addressCategories' => ['GlobalUnicast'],
    'externalCIDRs' => ['2606:4700:1::/64'], 'targetCIDRs' => ["$vip/128"],
    'externalPorts' => ['443'], 'targetPorts' => ['442-444']];
$nat = ['name' => 'nat6', 'families' => ['IPv6'], 'addressCategories' => ['ULA'],
    'externalCIDRs' => ['fd40::2/128'], 'targetCIDRs' => ["$vip/128"]] + rule();
$config = StateStore::configuration($store->mappings());
foreach ([['families' => ['IPv4', 'IPv6']], ['addressTypes' => ['Static']], ['modes' => ['DNAT']],
    ['modes' => ['DNAT', 'Firewall'], 'addressTypes' => ['Static', 'Direct']]] as $bad) {
    rejects(fn() => StaticPolicy::config(['rules' => [$bad + ['enabled' => false] + $direct]] + $config));
}
$tcpOnly = ['protocols' => ['TCP']] + $direct;
$natUdp = ['protocols' => ['UDP']] + $nat;
$keys = StaticProfile::combinations([$tcpOnly, $natUdp, $tcpOnly]);
verify($keys === ['IPv6/DNAT/UDP/Static', 'IPv6/Firewall/TCP/Direct']);
verify(!StaticProfile::profiles($keys, ['IPv6/DNAT/TCP/Static', 'IPv6/Firewall/UDP/Direct']));
verify(StaticProfile::profiles($keys, ['IPv6/Firewall/TCP/Direct']) === [(array)$steps[0]->response->body->profiles[0]]);
foreach ($steps[1]->invalidCandidates as $item) {
    verify(StaticPolicy::invalid($item) === 'InvalidEntry');
}
foreach ([['interface' => 'lan'], ['externalPort' => 444, 'targetPort' => 444]] as $bad) {
    verify(StaticPolicy::denial((object)($bad + (array)$tcp->mapping), ['rules' => [$direct]] + $config) === 'LocalDenied');
}
foreach ([[$tcpOnly, $natUdp], [['targetPorts' => ['444']] + $direct, ['externalPorts' => ['444']] + $direct],
    [['targetCIDRs' => ['2606:4700:1::/64']] + $direct], [['addressCategories' => ['ULA']] + $direct]] as $rules) {
    verify(StaticPolicy::denial($udp->mapping, ['rules' => $rules] + $config) === 'LocalDenied');
}

// A Firewall-only grant must not trigger collection or widen a second rule's WAN address set.
configure($store, $service, ['rules' => [$direct], 'maxEndpoints' => 0]);
$probed = false;
$empty = InterfaceQuery::discover($store->mappings(), static function () use (&$probed) {
    $probed = true;
});
verify(!$probed && $empty['interfaces'] === []);
verify(StaticProfile::authorized([$direct]));
InterfaceFacts::$addresses6 = ['fd40::2', '2606:4700:1::3'];
$mixed = ['rules' => [$direct, $nat]] + $config;
$items = InterfaceQuery::discover($mixed, InterfaceFacts::current(...))['interfaces'];
verify(count($items) === 1 && array_column($items[0]['addresses'], 'address') === ['fd40::2']);
InterfaceFacts::$addresses6 = null;
$check = clone $steps[2]->request->body;
$check->expectedRevision = $store->snapshot()['revision'];
verify(array_column($service->execute('check', $check)['results'], 'decision') === ['Allow', 'Allow', 'Deny']);
RuntimeReader::$local[] = $vip;
verify($service->execute('check', $check)['results'][0]['reason'] === 'LocalDenied');
verify(applyBatch($store, $service, [$tcp])['results'][0]['reason'] === 'LocalDenied');
array_pop(RuntimeReader::$local);
$facts = ['link' => 'Up', 'device' => 'vtnet2', 'ipv6Enabled' => true, 'nat' => [], 'local' => [], 'addresses' => ['IPv6' => null]];
$entry = (array)$tcp->mapping;
foreach (['Up' => null, 'Down' => 'LinkDown', 'Unknown' => 'EvidenceIncomplete'] as $link => $reason) {
    verify(StaticAllocation::eligibility($store->mappings(), $entry, ['link' => $link] + $facts) === $reason);
}

// Even a deletion already verified within this batch retains both keys until the next request.
$translated = (array)example('ipv6-mode-switch')[1]->response->body->mappings[0]->mapping;
$sameIngress = ['externalAddress' => $vip, 'externalPort' => 443, 'targetAddress' => 'fd92::3'] + $translated;
foreach ([$translated, $sameIngress] as $before) {
    $plan = StaticAllocation::plan($store->mappings(), $facts, null, time(), new StaticSharing(),
        ['@new' => $entry], ['@prior' => ['entry' => $before]]);
    verify($plan['denied'] === ['@new' => 'EntryConflict']);
}
$natOp = (object)['intent' => 'Create', 'mapping' => (object)$translated];
configure($store, $service, ['rules' => [$nat, $direct]]);
InterfaceFacts::$addresses6 = ['fd40::2'];
foreach ([[$natOp, $tcp], [$tcp, $natOp]] as [$from, $to]) {
    verify(applyBatch($store, $service, [$from])['results'][0]['reason'] === 'CapacityExceeded');
    $switch = applyBatch($store, $service, [$to], [$from->mapping->mappingId]);
    verify(array_column($switch['results'], 'outcome') === ['Deleted', 'Rejected']);
    verify($switch['results'][1]['reason'] === 'EntryConflict' && !$store->mappings()['records']);
}
InterfaceFacts::$addresses6 = null;

// Capacity-only admission uses SQLite without attempting to load an anchor.
$reply = applyBatch($store, $service, [$tcp, $udp]);
verify(array_column($reply['results'], 'reason') === ['CapacityExceeded', 'CapacityExceeded']);
$records = $store->mappings()['records'];
verify(StaticAllocation::usage($records) === ['mappings' => 2, 'endpoints' => 0] && !StaticAnchor::$writes);
$db = new \SQLite3("$dir/state.sqlite");
$db->enableExceptions(true);
verify($db->querySingle('PRAGMA user_version') === 10);
installLegacy($db, $store->mappings(), 7);
rejects(fn() => $store->snapshot());
rejects(fn() => $store->mappings(true)); // Even cleanup cannot reinterpret a v7 row as Direct.
$db->exec('PRAGMA user_version=8');
$db->close();
verify($store->mappings()['records'] === $records);
verify(!$service->maintenance('disable', '{}')['risks']);
$state = $store->mappings();
$row = $state['records']['@' . $tcp->mapping->mappingId];
$identity = ['expectedRevision' => $state['revision'], 'mappingVersion' => $row['mappingVersion'], 'mapping' => $entry];
$clean = fn($body) => $service->maintenance('cleanup', json_encode($body, JSON_THROW_ON_ERROR));
rejects(fn() => $clean(['mappingVersion' => '999'] + $identity));
rejects(fn() => $clean(['mapping' => ['protocol' => 'UDP'] + $entry] + $identity));
verify($clean($identity)['accepted']);
verify(array_keys($store->mappings()['records']) === ['@' . $udp->mapping->mappingId] && !StaticAnchor::$writes);

// A v7 rule that could accidentally grant Direct under v8 remains unreadable even after cleanup.
verify($clean(['expectedRevision' => $store->mappings()['revision'], 'mapping' => (array)$udp->mapping,
    'mappingVersion' => $records['@' . $udp->mapping->mappingId]['mappingVersion']])['accepted']);
$db = new \SQLite3("$dir/state.sqlite");
verify($db->querySingle('PRAGMA user_version') === 8);
$db->exec('PRAGMA user_version=7');
$unreadable = $store->mappings(true);
verify($unreadable['policyUnreadable'] && !$unreadable['rules']);
$store->locked(fn() => $store->saveMappings($unreadable));
verify($db->querySingle('PRAGMA user_version') === 7);
rejects(fn() => $store->snapshot());
$db->close();
