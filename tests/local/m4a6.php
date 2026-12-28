<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../m4a6/VerifiedBuild.php';
require __DIR__ . '/../m4a6/fixture.php';
require __DIR__ . '/../support/simulation.php';

function file_get_contents(string $file, ...$args): string|false
{
    if (!in_array($file, ['/usr/local/opnsense/version/core', '/usr/local/opnsense/version/external-nat'], true)) {
        return \file_get_contents($file, ...$args);
    }
    $core = basename($file) === 'core';
    return json_encode(['product_version' => $core ? '26.7' : VerifiedBuild::FULL_VERSION,
        'product_id' => $core ? 'opnsense' : 'os-external-nat', 'product_arch' => 'amd64'], JSON_THROW_ON_ERROR);
}

InterfaceFacts::$addresses6 = ['fd40::2'];
$policy = static function ($mode) use ($store, $service): void {
    configure($store, $service, labPolicy($mode));
    if ($service->needsRebind()) {
        $service->execute('rebind', (object)[]);
    }
    verify(count(Snapshot::capabilities(Snapshot::local($store))['profiles']) === match ($mode) {
        'clear' => 0, 'revoke' => 6, default => 10,
    });
};
$apply = static function ($ids, $reject = '') use ($store, $service): array {
    $reply = writeBatch($store, $service, 'apply', $ids);
    verify(!$reply['risks']);
    foreach (str_split($ids) as $id) {
        verify($reply['results']["m-$id"]['outcome'] === (str_contains($reject, $id) ? 'Rejected' : 'Accepted'), $ids . ' ' . $id);
    }
    inventory($store->mappings());
    return $reply['results'];
};
$drop = static fn($ids) => writeBatch($store, $service, 'delete', $ids);
$policy('full');
$apply('tuvw');
$drop('vw');
$apply('fg');
$drop('tufg');
foreach (['addresses' => ['ti', 'h'], 'ports' => ['th', 'i']] as $mode => [$ids, $denied]) {
    $policy($mode);
    $apply($ids);
    $apply($denied, $denied);
    $drop($ids);
}
$policy('full');
$apply('thij');
$drop('thij');
InterfaceFacts::$addresses = [WAN4[0]];
$policy('single');
$apply('a');
$service->inspectCycle();
InterfaceFacts::$monotonic += 61000;
$service->inspectCycle();
verify(isset(StaticAnchor::$live['@m-a/10.40.0.2']));
foreach (['ts', 'st'] as $ids) {
    verify($apply($ids, 't')['m-t']['reason'] === 'EntryConflict');
    $drop('s');
}
$drop('a');
$policy('quota');
$apply('sb');
verify(array_keys(StaticAnchor::$live) === ['@m-b/10.40.0.2']);
$apply('c', 'c');
$drop('b');
verify(isset(StaticAnchor::$live['@m-s']));
$drop('s');
$policy('full');
InterfaceFacts::$addresses6 = ['fd40::2', ...WAN6];
$apply('abcd');
InterfaceFacts::$monotonic += 61000;
$service->inspectCycle();
verify(count(StaticAnchor::$live) === 6);
foreach ([1, 0] as $index) {
    InterfaceFacts::$addresses = [WAN4[$index]];
    InterfaceFacts::$addresses6 = ['fd40::2', WAN6[$index]];
    $service->inspectCycle();
    verify(!isset(StaticAnchor::$live['@m-a/' . WAN4[1 - $index]]));
    InterfaceFacts::$monotonic += 61000;
    $service->inspectCycle();
    verify(count(StaticAnchor::$live) === 4 && isset(StaticAnchor::$live['@m-a/' . WAN4[$index]],
        StaticAnchor::$live['@m-c/' . WAN6[$index]]));
}
$drop('bcd');
$apply('sf');
$service->inspectCycle();
verify(count(StaticAnchor::$live) === 3);
$before = StaticAnchor::$live;
StaticAnchor::$live = [];
$fresh = new MappingService(simulatedStore($dir));
$fresh->inspectCycle();
verify(StaticAnchor::$live == $before);
$policy('revoke');
unset($before['@m-a/10.40.0.2']);
verify(count($before) === 2 && StaticAnchor::$live == $before);
$drop('asf');
InterfaceFacts::$addresses = WAN4;
$policy('full');
$apply('thijsuvw');
verify(count(StaticAnchor::$live) === 8);
$drop('thijsuvw');
$policy('clear');
verify(!$store->mappings()['records'] && !StaticAnchor::$live);

// Validate the three independent LB policies against the same lab gate.
require __DIR__ . '/../m4a5/lb-policy.php';
require __DIR__ . '/../m4a6/lb-policy.php';
foreach (['combined' => [1, 3, 2], 'firewall' => [6, 4, 4], 'dynamic' => [4, 4, 6]] as $scenario => [$size, $logical, $actual]) {
    $config = $scenario === 'dynamic' ? lbPolicy() : staticLBPolicy($scenario);
    configure($store, $service, $config);
    $local = Snapshot::local($store);
    $limits = Snapshot::limits($local);
    $profiles = Snapshot::capabilities($local)['profiles'];
    verify(count($profiles) === $size && $limits['maxMappings'] === $logical && $limits['maxEndpoints'] === $actual);
    foreach ($profiles as $profile) {
        verify($profile['multipleExternalEntries'] === match ($scenario) {
            'combined' => ['Combined'], 'firewall' => [], 'dynamic' => $profile['family'] === 'IPv6' ? ['Addresses'] : [],
        });
    }
    $policy('clear');
}
