<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$v4 = ['addressTypes' => ['Dynamic']] + rule();
$v6 = ['name' => 'v6', 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
    'externalCIDRs' => ['2606:4700::/64']] + $v4;
InterfaceFacts::$device = 'pppoe0';
InterfaceFacts::$instance = '1.2.3.4.5';
InterfaceFacts::$addresses = ['10.40.0.2'];
InterfaceFacts::$addresses6 = ['2606:4700::2'];
configure($store, $service, ['rules' => [$v4, $v6], 'maxEndpoints' => 2]);
$base = ['interface' => 'wan', 'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Dynamic',
    'externalPort' => 8443, 'targetPort' => 443];
$create = static fn($id, $family, $ip) => ['intent' => 'Create',
    'mapping' => ['mappingId' => $id, 'family' => $family, 'targetAddress' => $ip] + $base];
$batch = [$create('v4', 'IPv4', '10.50.0.2'), $create('v6', 'IPv6', 'fd92::40')];
verify(array_column(applyBatch($store, $service, $batch)['results'], 'outcome') === ['Accepted', 'Accepted']);
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify(count(StaticAnchor::$live) === 2);
$original = StaticAnchor::$live;
$writes = StaticAnchor::$writes;
// Both formats can coexist after an upgrade. The legacy instance is irrelevant
// only if the boot and device match. Neither format should force a PF rewrite.
$state = $store->mappings();
$key = '@v4/10.40.0.2';
verify(json_decode($state['records'][$key]['binding']) === ['boot1', 'pppoe0']);
$state['records'][$key]['binding'] = json_encode(['boot1', 'pppoe0', 'pppoe0/10/old/pppoe']);
$state = $store->locked(fn() => $store->saveMappings($state));
$facts = InterfaceFacts::current('wan');
foreach ([['boot' => 'boot2'], ['device' => 'pppoe1']] as $change) {
    verify(DynamicFollow::bindingChanged($state['records'][$key], $change + $facts));
}
verify(DynamicFollow::bindingChanged(['binding' => '["boot1","pppoe0",null]'] + $state['records'][$key], $facts));
$before = $service->execute('observe', (object)[]);
verify($before['changeToken'] !== null);
InterfaceFacts::$instance = '1.2.3.4.6';
$console = $service->execute('mappings', (object)[]);
verify($console['coverage']['runtime'] && $console['changeToken'] === $before['changeToken']);
foreach ($console['mappings'] as $row) {
    verify($row['endpoints'][0]['runtime']['result'] === 'Match');
}
InterfaceFacts::$monotonic += 1000;
$service->inspectCycle();
$after = $service->execute('observe', (object)[]);
verify($after['changeToken'] === $before['changeToken'] && $store->mappings() === $state
    && StaticAnchor::$live === $original && StaticAnchor::$writes === $writes);
// A missing PF pair can still be repaired at its old version. The reload
// rechecks both pairs under a fresh session before and after the write.
unset(StaticAnchor::$live[$key]);
StaticAnchor::$afterLoad = static function (): void {
    InterfaceFacts::$instance = '1.2.3.4.7';
};
$service->inspectCycle();
verify(!StaticAnchor::$afterLoad && StaticAnchor::$live[$key] === $original[$key]
    && $store->mappings() === $state && StaticAnchor::$writes === $writes + 1);

// A confirmed link loss still withdraws both. Only a poll can reauthorize
// the same address. An unreadable IPv6 family need not strand healthy IPv4.
InterfaceFacts::$link = 'Down';
$service->inspectCycle();
verify(!StaticAnchor::$live && array_keys($store->mappings()['records']) === ['@v4', '@v6']);
InterfaceFacts::$link = 'Up';
InterfaceFacts::$instance = '1.2.3.4.8';
verify(!$service->execute('observe', (object)[])['mappings'][0]['endpoints'] && !StaticAnchor::$live);
InterfaceFacts::$addresses6 = null;
InterfaceFacts::$monotonic++;
try {
    $service->inspectCycle();
    verify(false, 'incomplete family must remain visible');
} catch (\RuntimeException $error) {
    verify($error->getMessage() === 'Incomplete inspection');
}
$view = $service->execute('observe', (object)[]);
verify(!$view['coverage']['runtime'] && $view['changeToken'] === null && !$view['risks']);
verify(array_keys(StaticAnchor::$live) === [$key]);
$kept = StaticAnchor::$live[$key]['endpointVersion'];
verify($kept > $original[$key]['endpointVersion']);
InterfaceFacts::$addresses6 = ['2606:4700::2'];
$service->inspectCycle();
verify(count(StaticAnchor::$live) === 1);
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify(count(StaticAnchor::$live) === 2 && StaticAnchor::$live[$key]['endpointVersion'] === $kept
    && StaticAnchor::$live['@v6/2606:4700::2']['endpointVersion'] > $original['@v6/2606:4700::2']['endpointVersion']);
// Losing sight of a family with a live pair is not the empty-family exception.
$oldPair = $store->mappings()['records'][$key];
$partial = ['device' => InterfaceFacts::$device, 'bindingKnown' => ['IPv4' => false]];
verify(!DynamicFollow::bindingChanged($oldPair, $partial));
verify(!DynamicFollow::bindingChanged($oldPair, $partial + ['boot' => InterfaceFacts::$boot]));
verify(DynamicFollow::bindingChanged($oldPair, $partial + ['boot' => 'next-boot']));
InterfaceFacts::$addresses6 = null;
InterfaceFacts::$instance = '1.2.3.4.9';
verify($service->execute('inspect', (object)[])['failure'] && !$service->needsRebind());
verify(count(StaticAnchor::$live) === 2);
InterfaceFacts::$addresses6 = ['2606:4700::2'];
applyBatch($store, $service, [], ['v4', 'v6']);
verify(!StaticAnchor::$live && !$store->mappings()['records']);
