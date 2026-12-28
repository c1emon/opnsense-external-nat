<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$a = '2606:4700::2';
$b = '2606:4700::10';
$rule = ['addressTypes' => ['Dynamic'], 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
    'externalCIDRs' => ['2606:4700::/64']] + rule();
$profile = ['family' => 'IPv6', 'mode' => 'DNAT', 'addressType' => 'Dynamic', 'protocol' => 'TCP',
    'multipleExternalEntries' => ['Addresses']];
$mapping = ['mappingId' => 'multi', 'interface' => 'wan', 'family' => 'IPv6', 'mode' => 'DNAT',
    'protocol' => 'TCP', 'addressType' => 'Dynamic', 'externalPort' => 8443,
    'targetAddress' => 'fd92::40', 'targetPort' => 443];
$op = ['intent' => 'Create', 'mapping' => $mapping];
$observe = static fn() => $service->execute('observe', (object)[])['mappings'][0];
$endpoints = static fn() => array_column($observe()['endpoints'], null, 'address');
$poll = static function (int $ms = 0) use ($service): void {
    InterfaceFacts::$monotonic += $ms;
    $service->inspectCycle();
};
InterfaceFacts::$addresses6 = [$b, $a];
configure($store, $service, ['rules' => [$rule], 'maxEndpoints' => 1]);
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$poll(60000);
verify(!$endpoints() && count($observe()['waiting']) === 2 && $observe()['waiting'][0]['reason'] === 'EntryConflict');
configure($store, $service, ['sharing' => [$profile]]);
$poll();
$first = $endpoints();
verify(array_keys($first) === [$a] && $observe()['waiting'] === [['address' => $b, 'reason' => 'CapacityExceeded']]);
configure($store, $service, ['maxEndpoints' => 2]);
$poll();
$both = $endpoints();
verify(count($both) === 2 && $both[$a]['endpointVersion'] === $first[$a]['endpointVersion']);
verify(StaticAllocation::usage($store->mappings()['records']) === ['mappings' => 1, 'endpoints' => 2]);
verify(count(StaticAnchor::$live) === 2 && substr_count(StaticAnchor::render(array_filter($store->mappings()['records'],
    static fn($row) => isset($row['parent']))), 'rdr on') === 2);
rejects(fn() => configure($store, $service, ['sharing' => []]));
InterfaceFacts::$addresses6 = [$b];
$poll(1000);
verify(array_keys($endpoints()) === [$b] && count(StaticAnchor::$live) === 1);
InterfaceFacts::$addresses6[] = $a;
$poll();
$poll(60000);
$back = $endpoints();
verify(count($back) === 2 && $back[$a]['endpointVersion'] > $both[$a]['endpointVersion']
    && $back[$b]['endpointVersion'] === $both[$b]['endpointVersion'] && $back[$b]['commit'] === $both[$b]['commit']);
// A partially revoked rule keeps the other address, then full revocation stops the declaration.
configure($store, $service, ['rules' => [['externalCIDRs' => ["$b/128"]] + $rule]]);
verify(array_keys($endpoints()) === [$b] && count(StaticAnchor::$live) === 1);
configure($store, $service, ['rules' => []]);
verify(!StaticAnchor::$live && $observe()['phase'] === 'Stopped');
configure($store, $service, ['rules' => [$rule]]);
$poll();
verify(!StaticAnchor::$live && $observe()['phase'] === 'Stopped');
verify(applyBatch($store, $service, [['intent' => 'Restore'] + $op])['results'][0]['outcome'] === 'Accepted');
$poll(60000);
verify(count(StaticAnchor::$live) === 2);
// An unreadable family alone proves no loss. A new binding independently
// invalidates both old endpoints even if IPv6 has not come up yet.
$prior = $endpoints();
InterfaceFacts::$addresses6 = null;
verify($service->execute('inspect', (object)[])['failure']);
verify(count(StaticAnchor::$live) === 2);
InterfaceFacts::$instance = 'redial';
StaticAnchor::$onRead = static function (): void {
    // The poll proved the binding change, but the subsequent probe fails.
    StaticAnchor::$onRead = null;
    InterfaceFacts::$link = 'Unknown';
};
verify($service->execute('inspect', (object)[])['failure']);
verify(InterfaceFacts::$link === 'Unknown' && !StaticAnchor::$live && !$endpoints());
InterfaceFacts::$link = 'Up';
InterfaceFacts::$addresses6 = [$a, $b];
$poll();
$poll(59999);
verify(!StaticAnchor::$live);
$poll(1);
verify(count(StaticAnchor::$live) === 2 && $endpoints()[$a]['endpointVersion'] > $prior[$a]['endpointVersion']);
// One altered destination stops the whole mapping and preserves its deviation.
$key = '@multi/' . $b;
StaticAnchor::$live[$key]['rdrRules'][0] = str_replace('fd92::40', 'fd92::41', StaticAnchor::$live[$key]['rdrRules'][0]);
$stopped = $observe();
verify($stopped['phase'] === 'Stopped' && !StaticAnchor::$live
    && $stopped['deviations'][0]['targetAddress'] === 'fd92::41' && $stopped['deviations'][0]['withdrawal'] === 'Verified');
verify(applyBatch($store, $service, [], ['multi'])['results'][0]['outcome'] === 'Deleted');
verify(!$store->mappings()['records']);
