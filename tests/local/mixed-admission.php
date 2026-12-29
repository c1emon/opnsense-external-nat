<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

configure($store, $service, ['rules' => [['addressTypes' => ['Static', 'Dynamic'], 'externalPorts' => ['8443-8446']] + rule()]]);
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

// A new Dynamic owner, a Static contender and the live Dynamic pair share one build sample.
$state = $store->mappings();
$pf = StaticAnchor::read($state['records']);
$facts = $store->stability->read($state, InterfaceFacts::current('wan'))
    + ['local' => RuntimeReader::localAddresses(), 'nat' => $pf['nat']];
$new = ['@free' => $free['mapping'], '@second' => ['mappingId' => 'second', 'externalPort' => 8446,
    'targetPort' => 445] + $state['records']['@owner']['entry']];
$plan = fn($sharing) => StaticAllocation::plan($state, $facts, $pf, time(), $sharing, $new);
SimulatedBuild::$readableThrough = SimulatedBuild::$samples + 1;
$qualified = DeviceCapabilities::sharing($state);
$allowed = $plan($qualified);
verify(array_keys($allowed['open']) === ['@free', '@second/10.40.0.2'] && !$allowed['denied']);
verify(SimulatedBuild::$samples === SimulatedBuild::$readableThrough);
$unavailable = DeviceCapabilities::sharing($state);
SimulatedBuild::$readableThrough = PHP_INT_MAX;
$samples = SimulatedBuild::$samples;
$denied = $plan($unavailable);
verify(!$denied['open'] && $denied['denied']['@second'] === 'UnsupportedProfile'
    && $denied['dynamic']['reasons']['@owner'] === 'EvidenceIncomplete');
verify(!StaticAllocation::canExpand($state, $pf, $facts, [], $unavailable));
verify($plan($qualified) === $allowed && SimulatedBuild::$samples === $samples);
verify($service->execute('observe', (object)[])['changeToken'] !== null && SimulatedBuild::$samples === $samples + 1);

// Losing qualification between the batch and individual admission still rejects the new owner.
$second = $new['@second'];
unset($second['externalAddress']);
SimulatedBuild::$readableThrough = SimulatedBuild::$samples + 1;
$result = applyBatch($store, $service, [['intent' => 'Create', 'mapping' => $second]])['results'][0];
verify($result['outcome'] === 'Rejected' && $result['reason'] === 'UnsupportedProfile'
    && SimulatedBuild::$samples === SimulatedBuild::$readableThrough + 1 && $store->mappings() === $state);
SimulatedBuild::$readableThrough = PHP_INT_MAX;

// Rebind plans twice, then takes independent samples just before and after the load.
verify(applyBatch($store, $service, [['intent' => 'Create', 'mapping' => $second]])['results'][0]['outcome'] === 'Accepted');
$samples = SimulatedBuild::$samples;
StaticAnchor::$afterLoad = static function () use (&$loaded): void {
    $loaded = SimulatedBuild::$samples;
    SimulatedBuild::$readable = false;
};
$service->execute('rebind', (object)[]);
verify($loaded === $samples + 3 && SimulatedBuild::$samples === $loaded + 1);
verify($store->mappings()['records']['@second/10.40.0.2']['result'] === 'Failed'
    && StaticAnchor::$live === ['@owner/10.40.0.2' => $owner]);
SimulatedBuild::$readable = true;
verify(applyBatch($store, $service, [], ['second'])['results'][0]['outcome'] === 'Deleted');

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
