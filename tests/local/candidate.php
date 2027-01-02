<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

// Replace only the two product metadata files. Use the packaged VerifiedBuild.
function file_get_contents(string $file, ...$args): string|false
{
    global $products;
    return in_array($file, ['/usr/local/opnsense/version/core', '/usr/local/opnsense/version/external-nat'], true)
        ? json_encode($products[basename($file)], JSON_THROW_ON_ERROR)
        : \file_get_contents($file, ...$args);
}

$products = [
    'core' => ['product_version' => '26.7', 'product_id' => 'opnsense', 'product_arch' => 'amd64'],
    'external-nat' => ['product_version' => '1.0.2', 'product_id' => 'os-external-nat', 'product_arch' => 'amd64'],
];
$dir = sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8));
$store = simulatedStore($dir);
$store->initialize();
$initial = Snapshot::local($store);
verify(!$initial['registerAnchors'] && !$initial['authorized'] && $initial['sharing'] === []
    && $initial['combinations'] === [] && $initial['maxMappings'] === 0 && $initial['maxEndpoints'] === 0);
verify(Snapshot::capabilities($initial)['profiles'] === []);
unlink($dir . '/state.sqlite');
rmdir($dir);
unlink($dir . '.lock');
unlink($dir . '.lock.hint');

// Request maximum local sharing for every DNAT profile, including unqualified ones.
$expected = [
    'IPv4/DNAT/TCP/Static' => ['Combined'], 'IPv4/DNAT/UDP/Static' => [],
    'IPv6/DNAT/TCP/Static' => [], 'IPv6/DNAT/UDP/Static' => [],
    'IPv6/Firewall/TCP/Direct' => [], 'IPv6/Firewall/UDP/Direct' => [],
    'IPv4/DNAT/TCP/Dynamic' => [], 'IPv4/DNAT/UDP/Dynamic' => [],
    'IPv6/DNAT/TCP/Dynamic' => ['Addresses'], 'IPv6/DNAT/UDP/Dynamic' => ['Addresses'],
];
$sharing = [];
foreach (array_keys($expected) as $key) {
    [$family, $mode, $protocol, $addressType] = explode('/', $key);
    if ($mode === 'DNAT') {
        $sharing[] = compact('family', 'mode', 'protocol', 'addressType') + ['multipleExternalEntries' => ['Combined']];
    }
}
$policy = ['authorized' => true, 'registerAnchors' => true, 'combinations' => StaticProfile::COMBINATIONS,
    'sharing' => $sharing];
$discover = static fn(array $changes = []) => Snapshot::capabilities(DeviceCapabilities::build() + $changes + $policy);
foreach (['26.7' => 'baseline', '26.7.1' => 'unlisted'] as $version => $coverage) {
    $products['core']['product_version'] = $version;
    verify(DeviceCapabilities::platformCoverage(DeviceCapabilities::build()) === $coverage);
    $cap = $discover();
    verify($cap['compatibility'] === 'Full');
    verify(array_map(StaticSharing::key(...), $cap['profiles']) === array_keys($expected));
    verify(array_column($cap['profiles'], 'multipleExternalEntries') === array_values($expected));
}
verify($discover(['registerAnchors' => false])['profiles'] === []);
verify($discover(['authorized' => false])['profiles'] === []);
$single = $discover(['sharing' => []])['profiles'];
verify(array_column($single, 'multipleExternalEntries') === array_fill(0, count($expected), []));
$pure = $sharing[0];
$pure['multipleExternalEntries'] = ['Addresses', 'Ports'];
$one = ['combinations' => StaticProfile::combinations([rule()]), 'sharing' => [$pure]];
verify($discover($one)['profiles'] === [$pure]);
$entry = (array)example('create-delete')[1]->request->body->upsert[0]->mapping;
$mixed = [$entry, ['externalAddress' => '10.40.0.3', 'externalPort' => 8445] + $entry];
verify(!StaticSharing::permits($mixed, StaticSharing::index($discover($one)['profiles'])));
verify(StaticSharing::permits($mixed, StaticSharing::index([$discover()['profiles'][0]])));
$ports = array_map(static fn($p) => ['multipleExternalEntries' => ['Ports']] + $p, $sharing);
$single[0]['multipleExternalEntries'] = ['Ports'];
verify($discover(['sharing' => $ports])['profiles'] === $single);

$products['core']['product_version'] = '26.7';
foreach ($products as $name => $original) {
    $invalid = [['product_id' => 'other'], ['product_arch' => 'arm64']];
    if ($name === 'external-nat') {
        $invalid[] = ['product_version' => '0.10.0'];
        $invalid[] = ['product_version' => '1.0.0'];
        $invalid[] = ['product_version' => '1.0.1'];
        $invalid[] = ['product_version' => '1.0.3'];
    }
    foreach ($invalid as $change) {
        $products[$name] = $change + $original;
        $cap = $discover();
        verify($cap['compatibility'] === 'Unsupported' && $cap['profiles'] === []);
    }
    $products[$name] = $original;
}
