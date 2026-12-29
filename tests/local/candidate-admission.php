<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../m4a6/fixture.php';
require __DIR__ . '/../support/simulation.php';

// Exercise the packaged qualification matrix with all sharing switches off.
configure($store, $service, labPolicy('single'));
$items = array_values(array_intersect_key(entries(), array_flip(['t', 'f', 'a'])));
$check = fn() => $service->execute('check', MappingRequest::parse('check', json_encode([
    'expectedRevision' => $store->snapshot()['revision'], 'candidates' => $items,
], JSON_THROW_ON_ERROR)))['results'];
$apply = fn($intent) => applyBatch($store, $service, array_map(
    static fn($entry) => ['intent' => $intent, 'mapping' => $entry], $items
))['results'];
$denied = static function ($intent) use ($store, $check, $apply): void {
    $before = $store->mappings();
    $writes = StaticAnchor::$writes;
    $cap = Snapshot::capabilities(Snapshot::local($store));
    verify($cap['compatibility'] === 'Unsupported' && !$cap['profiles']);
    foreach ($check() as $result) {
        verify($result['decision'] === 'Deny' && $result['reason'] === 'UnsupportedProfile');
    }
    foreach ($apply($intent) as $result) {
        verify($result['outcome'] === 'Rejected' && $result['reason'] === 'UnsupportedProfile' && !$result['effects']);
    }
    verify($store->mappings() === $before && StaticAnchor::$writes === $writes && !StaticAnchor::$live);
};
SimulatedBuild::$architecture = 'arm64';
$denied('Create');
SimulatedBuild::$architecture = 'amd64';
SimulatedBuild::$readable = false;
verify(array_column($check(), 'decision') === ['Deny', 'Deny', 'Deny']);
verify(array_column($apply('Create'), 'outcome') === ['Rejected', 'Rejected', 'Rejected']);
verify(!$store->mappings()['records'] && !StaticAnchor::$live);
SimulatedBuild::$readable = true;
SimulatedBuild::$platform = '26.8';
verify(array_column($check(), 'decision') === ['Allow', 'Allow', 'Allow']);
verify(array_column($apply('Create'), 'outcome') === ['Accepted', 'Accepted', 'Accepted']);
verify(count(StaticAnchor::$live) === 2);
$disabled = $service->maintenance('disable', '{}');
verify($service->maintenance('enable', json_encode(['expectedRevision' => $disabled['revision']]))['accepted']);
SimulatedBuild::$plugin = 'other';
$denied('Restore');
SimulatedBuild::$plugin = VerifiedBuild::FULL_VERSION;
verify(array_column($apply('Restore'), 'outcome') === ['Accepted', 'Accepted', 'Accepted']);
SimulatedBuild::$architecture = 'arm64';
verify(array_column(applyBatch($store, $service, [], array_column($items, 'mappingId'))['results'], 'outcome')
    === ['Deleted', 'Deleted', 'Deleted']);
verify(!$store->mappings()['records'] && !StaticAnchor::$live);

// A capacity-only owner must requalify before acquiring its first endpoint.
$create = fn() => applyBatch($store, $service, [['intent' => 'Create', 'mapping' => $items[0]]])['results'][0];
configure($store, $service, ['maxEndpoints' => 0]);
verify($create()['reason'] === 'UnsupportedProfile');
SimulatedBuild::$architecture = 'amd64';
verify($create()['reason'] === 'CapacityExceeded');
configure($store, $service, ['maxEndpoints' => 1]);
SimulatedBuild::$architecture = 'arm64';
$waiting = $store->mappings();
$service->execute('rebind', (object)[]);
verify($store->mappings() === $waiting && !StaticAnchor::$live);
verify(applyBatch($store, $service, [], ['m-t'])['results'][0]['outcome'] === 'Deleted');

// Lose qualification after persisting Pending, then immediately after PF load.
foreach (['before', 'after'] as $when) {
    SimulatedBuild::$architecture = 'amd64';
    $writes = StaticAnchor::$writes;
    if ($when === 'before') {
        StaticAnchor::$onRead = static function () use ($store): void {
            if (($store->mappings()['records']['@m-t']['result'] ?? null) === 'Pending') {
                SimulatedBuild::$architecture = 'arm64';
                StaticAnchor::$onRead = null;
            }
        };
    } else {
        StaticAnchor::$afterLoad = static function (): void { SimulatedBuild::$architecture = 'arm64'; };
    }
    $result = $create();
    verify($result['outcome'] === 'Accepted' && $result['reason'] === 'VerifyFailed'
        && in_array('WithdrawalVerified', $result['effects'], true));
    verify(!StaticAnchor::$live && StaticAnchor::$writes === $writes + ($when === 'before' ? 0 : 2));
    verify(applyBatch($store, $service, [], ['m-t'])['results'][0]['outcome'] === 'Deleted');
}
