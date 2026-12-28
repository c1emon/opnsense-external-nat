<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$dynamic = ['addressTypes' => ['Dynamic', 'Static']] + rule();
configure($store, $service, ['rules' => [$dynamic], 'maxEndpoints' => 1]);
InterfaceFacts::$addresses = ['10.40.0.2'];
$service->inspectCycle();
InterfaceFacts::$monotonic += 60000;
$op = example('create-delete')[1]->request->body->upsert[0];
$dynamic = ['intent' => 'Create', 'mapping' => ['mappingId' => 'a', 'addressType' => 'Dynamic',
    'externalPort' => 8445, 'targetPort' => 444] + (array)$op->mapping];
unset($dynamic['mapping']['externalAddress']);
$results = applyBatch($store, $service, [$op, $dynamic])['results'];
verify(array_column($results, 'outcome') === ['Accepted', 'Accepted'] && $results[0]['reason'] === 'CapacityExceeded');
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ['@a/10.40.0.2']);
// Losing build qualification blocks expansion but not observation and cleanup.
SimulatedBuild::$readable = false;
$view = $service->execute('observe', (object)[]);
verify($view['coverage']['runtime'] && $view['coverage']['risks'] && !$view['risks']);
verify(applyBatch($store, $service, [], ['a'])['results'][0]['outcome'] === 'Deleted');
verify(!StaticAnchor::$live);
SimulatedBuild::$readable = true;
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ['@m-a']);
verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
applyBatch($store, $service, [$dynamic]);
$service->inspectCycle();
verify(count(StaticAnchor::$live) === 1);
InterfaceFacts::$link = 'Unknown';
$unknown = $service->execute('observe', (object)[]);
verify(!$unknown['coverage']['runtime'] && count(StaticAnchor::$live) === 1);
InterfaceFacts::$device = 'vtnet3';
$changed = $service->execute('observe', (object)[]);
verify(!$changed['coverage']['runtime'] && !StaticAnchor::$live && $changed['mappings'][0]['phase'] === 'Paused');
verify(applyBatch($store, $service, [], ['a'])['results'][0]['outcome'] === 'Deleted');

InterfaceFacts::$link = 'Up';
$service->inspectCycle();
InterfaceFacts::$monotonic += 60000;

// Observe the increased quota before rebind. Only the earlier ID can leave the queue.
configure($store, $service, ['maxEndpoints' => 0]);
$later = $dynamic;
$later['mapping']['mappingId'] = 'z';
verify(array_column(applyBatch($store, $service, [$later, $op])['results'], 'outcome') === ['Accepted', 'Accepted']);
configure($store, $service, ['maxEndpoints' => 1]);
$mappings = $service->execute('observe', (object)[])['mappings'];
verify(!StaticAnchor::$live && array_column($mappings, 'reasons') === [['CapacityExceeded'], []]);
verify($mappings[0]['waiting'] === [['address' => '10.40.0.2', 'reason' => 'CapacityExceeded']]
    && !isset($mappings[1]['waiting']));
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ['@m-a']);
applyBatch($store, $service, [], ['m-a', 'z']);

// A first simultaneous concrete collision has no winner, even if quota could fit one.
$dynamic['mapping']['externalPort'] = 8443;
$results = applyBatch($store, $service, [$dynamic, $op])['results'];
verify(array_column($results, 'outcome') === ['Accepted', 'Accepted']);
$service->inspectCycle();
$view = $service->execute('observe', (object)[]);
verify(!StaticAnchor::$live && array_column($view['mappings'], 'reasons') === [['EntryConflict'], ['EntryConflict']]);
applyBatch($store, $service, [], ['m-a']);
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ['@a/10.40.0.2']);
applyBatch($store, $service, [], ['a']);

// The admin rule disappears after the dynamic declaration is saved but before the static write.
$dynamic['mapping']['externalPort'] = 8445;
StaticAnchor::$nat = ['rdr on vtnet3 inet proto tcp from any to 10.40.0.2 port = 8445 -> 10.50.0.12 port 443'];
StaticAnchor::$onRead = static function () use ($store): void {
    if (isset($store->mappings()['records']['@a'])) {
        StaticAnchor::$nat = [];
        StaticAnchor::$onRead = null;
    }
};
$results = applyBatch($store, $service, [$dynamic, $op])['results'];
verify(!StaticAnchor::$onRead && !StaticAnchor::$live && $results[1]['reason'] === 'CapacityExceeded');
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ['@a/10.40.0.2']);

// A Static-only repair after an observe reply must not poll unrelated Dynamic grants.
applyBatch($store, $service, [], ['a', 'm-a']);
$v6 = ['name' => 'v6', 'families' => ['IPv6'], 'addressTypes' => ['Dynamic'],
    'addressCategories' => ['GlobalUnicast'], 'externalCIDRs' => ['2606:4700::/64']] + rule();
configure($store, $service, ['rules' => [rule(), $v6]]);
InterfaceFacts::$addresses6 = ['2606:4700::2'];
$status = static fn() => InterfaceQuery::snapshot($store)['interfaces'][1]['addresses'][0]['state'];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
StaticAnchor::$live = [];
$service->dispatch('observe', '{}', static fn() => null);
verify(array_keys(StaticAnchor::$live) === ['@m-a']);
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify($status() === 'Stabilizing');
InterfaceFacts::$addresses = [];
InterfaceFacts::$monotonic += 60000;
$service->dispatch('observe', '{}', static fn() => null);
verify(!StaticAnchor::$live && $status() === 'Stabilizing');
$service->inspectCycle();
verify($status() === 'Available');

// A peer may add a Dynamic declaration between the reply and the new operation lock.
$dynamic['mapping']['family'] = 'IPv6';
$dynamic['mapping']['targetAddress'] = 'fd92::40';
$service->dispatch('observe', '{}', static function () use ($store, $dynamic): void {
    $peer = new MappingService($store);
    verify(applyBatch($store, $peer, [$dynamic])['results'][0]['outcome'] === 'Accepted');
});
verify(!StaticAnchor::$live);
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ['@a/2606:4700::2']);
