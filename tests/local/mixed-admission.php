<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

configure($store, $service, ['rules' => [['addressTypes' => ['Static', 'Dynamic']] + rule()]]);
InterfaceFacts::$addresses = ['10.40.0.2'];
$service->inspectCycle();
InterfaceFacts::$monotonic += 60000;
$static = example('create-delete')[1]->request->body->upsert[0];
$dynamic = ['intent' => 'Create', 'mapping' => ['mappingId' => 'owner', 'addressType' => 'Dynamic',
    'targetPort' => 444] + (array)$static->mapping];
unset($dynamic['mapping']['externalAddress']);
verify(applyBatch($store, $service, [$dynamic])['results'][0]['outcome'] === 'Accepted');
$service->inspectCycle();
$owner = StaticAnchor::$live['@owner/10.40.0.2'];

// A Static request colliding with a live Dynamic endpoint cannot compete for another target.
$free = ['intent' => 'Create', 'mapping' => ['mappingId' => 'free', 'externalPort' => 8445] + (array)$static->mapping];
foreach ([[$static, $free], [$free, $static]] as $batch) {
    $results = array_column(applyBatch($store, $service, $batch)['results'], null, 'mappingId');
    verify($results['m-a']['reason'] === 'EntryConflict' && $results['free']['outcome'] === 'Accepted');
    // The write advances the revision before inspection refreshes its hint.
    $snapshot = Snapshot::local($store);
    $status = Snapshot::status($snapshot);
    verify($status['health'] === 'Unknown' && $status['changeToken'] === null && $status['protection']['complete']);
    $service->inspectCycle();
    $fresh = Snapshot::local($store);
    verify($fresh['revision'] === $snapshot['revision'] && Snapshot::status($fresh)['health'] === 'Ready');
    verify(count(StaticAnchor::$live) === 2 && StaticAnchor::$live['@owner/10.40.0.2'] === $owner);
    verify(applyBatch($store, $service, [], ['free'])['results'][0]['outcome'] === 'Deleted');
}

// Reload a single anchor holding all three modes. A loss of Dynamic authorization must
// withdraw just that endpoint and must not change the surviving rule identities.
$firewall = example('ipv6-firewall')[3]->request->body->upsert[0];
$vip = $firewall->mapping->targetAddress;
$direct = ['name' => 'vip', 'enabled' => true, 'families' => ['IPv6'], 'modes' => ['Firewall'],
    'protocols' => ['TCP'], 'addressTypes' => ['Direct'], 'addressCategories' => ['GlobalUnicast'],
    'externalCIDRs' => ["$vip/128"], 'targetCIDRs' => ["$vip/128"],
    'externalPorts' => ['443'], 'targetPorts' => ['443']];
configure($store, $service, ['rules' => [['addressTypes' => ['Static', 'Dynamic']] + rule(), $direct]]);
InterfaceFacts::$addresses6 = [];
verify(array_column(applyBatch($store, $service, [$free, $firewall])['results'], 'outcome') === ['Accepted', 'Accepted']);
$service->inspectCycle();
$live = StaticAnchor::$live;
verify(count($live) === 3 && !$live['@' . $firewall->mapping->mappingId]['rdrRules']);
StaticAnchor::$live = [];
$service = new MappingService(simulatedStore($dir));
$service->inspectCycle();
verify(StaticAnchor::$live == $live);
configure($store, $service, ['rules' => [rule(), $direct]]);
unset($live['@owner/10.40.0.2']);
verify(StaticAnchor::$live == $live);
