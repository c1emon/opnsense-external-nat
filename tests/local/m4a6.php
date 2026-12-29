<?php
namespace Clemon\ExternalNat;

// Exercise the installed source gate, without the disposable device build override.
require __DIR__ . '/../m4a6/fixture.php';
require __DIR__ . '/../support/simulation.php';

function file_get_contents(string $file, ...$args): string|false
{
    if (!in_array($file, ['/usr/local/opnsense/version/core', '/usr/local/opnsense/version/external-nat'], true)) {
        return \file_get_contents($file, ...$args);
    }
    global $products;
    return json_encode($products[basename($file)], JSON_THROW_ON_ERROR);
}

$products = [
    'core' => ['product_version' => '26.7', 'product_id' => 'opnsense', 'product_arch' => 'amd64'],
    'external-nat' => ['product_version' => VerifiedBuild::FULL_VERSION, 'product_id' => 'os-external-nat', 'product_arch' => 'amd64'],
];
$dynamic = ['family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Dynamic'];
$enabled = ['registerAnchors' => true];
verify(DeviceCapabilities::dynamic($enabled, $dynamic));
$products['core']['product_version'] = '26.7.1';
$build = DeviceCapabilities::build();
verify(array_keys($build) === ['verifiedBuild', 'platformVersion', 'pluginVersion']);
verify(DeviceCapabilities::platformCoverage($build) === 'unlisted' && DeviceCapabilities::dynamic($enabled, $dynamic));
verify(!DeviceCapabilities::dynamic(['registerAnchors' => false], $dynamic));
verify(!DeviceCapabilities::profiles($build, false, VerifiedBuild::COMBINATIONS, []));
foreach (['core' => 'product_id', 'external-nat' => 'product_arch'] as $name => $field) {
    $original = $products[$name];
    $products[$name][$field] = 'other';
    verify(DeviceCapabilities::platformCoverage(DeviceCapabilities::build()) === 'incompatible');
    verify(!DeviceCapabilities::dynamic($enabled, $dynamic));
    unset($products[$name][$field]);
    rejects(fn() => DeviceCapabilities::build());
    verify(!DeviceCapabilities::dynamic($enabled, $dynamic));
    $products[$name] = $original;
}
foreach ([null, [], 27, '', ' ', "26.7\n"] as $bad) {
    $products['core']['product_version'] = $bad;
    rejects(fn() => DeviceCapabilities::build());
    verify(!DeviceCapabilities::full(['platformVersion' => $bad] + $build));
    verify(!DeviceCapabilities::dynamic($enabled, $dynamic));
}
// Exercise admission, address changes, restart and revocation on an unlisted platform.
$products['core']['product_version'] = '26.7.1';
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
