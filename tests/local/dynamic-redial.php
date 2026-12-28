<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$v4 = ['addressTypes' => ['Dynamic']] + rule();
$v6 = ['name' => 'v6', 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
    'externalCIDRs' => ['2606:4700::/64']] + $v4;
InterfaceFacts::$device = 'pppoe0';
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
InterfaceFacts::$instance = 'next';
$console = $service->execute('mappings', (object)[]);
verify(!$console['coverage']['runtime'] && StaticAnchor::$live === $original);
foreach ($console['mappings'] as $row) {
    verify($row['endpoints'][0]['runtime']['result'] === 'Mismatch');
}

// Old pairs are withdrawn together. With no unresolved effects, a missing
// IPv6 observation must not strand a healthy, independently rechecked IPv4.
InterfaceFacts::$addresses6 = null;
$partial = static function (int $advance) use ($service): void {
    InterfaceFacts::$monotonic += $advance;
    try {
        $service->inspectCycle();
        verify(false, 'incomplete family must remain visible');
    } catch (\RuntimeException $error) {
        verify($error->getMessage() === 'Incomplete inspection');
    }
    $view = $service->execute('observe', (object)[]);
    verify(!$view['coverage']['runtime'] && $view['changeToken'] === null && !$view['risks']);
};
$partial(0);
verify(!StaticAnchor::$live);
$partial(59999);
verify(!StaticAnchor::$live);
$partial(1);
verify(array_keys(StaticAnchor::$live) === ['@v4/10.40.0.2']);
$kept = StaticAnchor::$live['@v4/10.40.0.2']['endpointVersion'];
verify($kept > $original['@v4/10.40.0.2']['endpointVersion']);
InterfaceFacts::$addresses6 = ['2606:4700::2'];
$service->inspectCycle();
verify(count(StaticAnchor::$live) === 1);
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify(count(StaticAnchor::$live) === 2 && StaticAnchor::$live['@v4/10.40.0.2']['endpointVersion'] === $kept);
// Losing sight of a family with a live pair is not the empty-family exception.
InterfaceFacts::$addresses6 = null;
verify($service->execute('inspect', (object)[])['failure'] && !$service->needsRebind());
verify(count(StaticAnchor::$live) === 2);
InterfaceFacts::$addresses6 = ['2606:4700::2'];
applyBatch($store, $service, [], ['v4', 'v6']);
verify(!StaticAnchor::$live && !$store->mappings()['records']);
