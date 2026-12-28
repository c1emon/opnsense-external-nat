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

// A first simultaneous concrete collision has no winner, even if quota could fit one.
InterfaceFacts::$link = 'Up';
$service->inspectCycle();
InterfaceFacts::$monotonic += 60000;
$dynamic['mapping']['externalPort'] = 8443;
$results = applyBatch($store, $service, [$dynamic, $op])['results'];
verify(array_column($results, 'outcome') === ['Accepted', 'Accepted']);
$service->inspectCycle();
$view = $service->execute('observe', (object)[]);
verify(!StaticAnchor::$live && array_column($view['mappings'], 'reasons') === [['EntryConflict'], ['EntryConflict']]);
applyBatch($store, $service, [], ['m-a']);
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ['@a/10.40.0.2']);
